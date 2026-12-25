<?php
namespace verbb\abandonedcart\services;

use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Attempt;
use verbb\abandonedcart\models\Email;
use verbb\abandonedcart\models\Recovery;
use verbb\abandonedcart\models\SkippedCart;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;

use yii\db\Expression;

use DateTime;

use craft\commerce\db\Table as CommerceTable;
use craft\commerce\Plugin as Commerce;

use verbb\base\helpers\Avatar;

/**
 * Read-only queries behind the Overview, Carts, Customers and Sequences screens.
 */
class Reports extends Component
{
    // Constants
    // =========================================================================

    /**
     * A searched part of the Carts list with up to this many matching carts is read whole and sorted with the page. One
     * with more is read in list order until the page is full.
     */
    private const CART_SEARCH_WHOLE_LIMIT = 1000;

    // Public Methods
    // =========================================================================

    public function getCurrency(): string
    {
        return Commerce::getInstance()?->getStores()->getPrimaryStore()?->getCurrency()?->getCode() ?? 'USD';
    }

    public function hasAnyRecoveries(): bool
    {
        return (new Query())->from([Table::RECOVERIES])->exists();
    }

    public function countActiveRecoveries(?int $sequenceId = null): int
    {
        return (int)(new Query())
            ->from([Table::RECOVERIES])
            ->where(['status' => Recovery::STATUS_ACTIVE])
            ->andFilterWhere(['sequenceId' => $sequenceId])
            ->count();
    }

    /**
     * Carts entered, recovered and revenue per sequence since a date, keyed by sequence ID.
     */
    public function getSequenceStats(DateTime $since): array
    {
        $rows = (new Query())
            ->select([
                'sequenceId',
                'entered' => 'COUNT(*)',
                'recovered' => 'SUM(CASE WHEN [[status]] = :recovered THEN 1 ELSE 0 END)',
                'revenue' => 'SUM(CASE WHEN [[status]] = :recovered THEN [[orderTotal]] ELSE 0 END)',
            ])
            ->from([Table::RECOVERIES])
            ->where(['>=', 'abandonedAt', Db::prepareDateForDb($since)])
            ->andWhere(['not', ['sequenceId' => null]])
            ->groupBy(['sequenceId'])
            ->addParams([':recovered' => Recovery::STATUS_RECOVERED])
            ->all();

        $stats = [];

        foreach ($rows as $row) {
            $entered = (int)$row['entered'];
            $recovered = (int)$row['recovered'];
            $stats[(int)$row['sequenceId']] = [
                'entered' => $entered,
                'recovered' => $recovered,
                'revenue' => (float)$row['revenue'],
                'rate' => $entered ? $recovered / $entered : 0,
            ];
        }

        return $stats;
    }

    /**
     * Sent, clicked and credited recoveries per email since a date, keyed by email ID.
     *
     * Sends and clicks count by the date each email was sent. Credited recoveries count by the date their cart was
     * abandoned, as getSequenceStats() does, so a sequence's emails add up to its own recovered carts and revenue.
     *
     * @param Email[] $emails
     */
    public function getEmailStats(array $emails, DateTime $since): array
    {
        $ids = array_filter(array_map(static fn(Email $email): ?int => $email->id, $emails));

        if (!$ids) {
            return [];
        }

        $sent = (new Query())
            ->select(['emailId', 'count' => 'COUNT(*)'])
            ->from([Table::ATTEMPTS])
            ->where(['emailId' => $ids])
            // With `status = 'sent'`, MySQL can read every email ever sent to count the ones since the date. A range
            // matches the same rows, and MySQL then uses the index on email, status and sent date. BETWEEN doesn't
            // help, because MySQL turns it back into `=`.
            ->andWhere(['>=', 'status', Attempt::STATUS_SENT])
            ->andWhere(['<=', 'status', Attempt::STATUS_SENT])
            ->andWhere(['>=', 'sentAt', Db::prepareDateForDb($since)])
            ->groupBy(['emailId'])
            ->pairs();

        $clicked = (new Query())
            ->select(['a.emailId', 'count' => 'COUNT(DISTINCT [[v.attemptId]])'])
            ->from(['v' => Table::VISITS])
            ->innerJoin(['a' => Table::ATTEMPTS], '[[a.id]] = [[v.attemptId]]')
            // Only sent attempts have a sent date, so matching the status changes nothing but lets the sent-date index
            // bound the window rather than reading every attempt these emails ever made.
            ->where(['a.emailId' => $ids, 'a.status' => Attempt::STATUS_SENT, 'v.result' => 'restored'])
            ->andWhere(['>=', 'a.sentAt', Db::prepareDateForDb($since)])
            ->groupBy(['a.emailId'])
            ->pairs();

        $credited = (new Query())
            ->select(['a.emailId', 'count' => 'COUNT(*)', 'revenue' => 'SUM([[r.orderTotal]])'])
            ->from(['r' => Table::RECOVERIES])
            ->innerJoin(['a' => Table::ATTEMPTS], '[[a.id]] = [[r.creditedAttemptId]]')
            ->where(['a.emailId' => $ids, 'r.status' => Recovery::STATUS_RECOVERED])
            ->andWhere(['>=', 'r.abandonedAt', Db::prepareDateForDb($since)])
            ->groupBy(['a.emailId'])
            ->all();

        $stats = [];

        foreach ($ids as $id) {
            $sentCount = (int)($sent[$id] ?? 0);
            $stats[$id] = [
                'sent' => $sentCount,
                'clicked' => (int)($clicked[$id] ?? 0),
                'clickRate' => $sentCount ? (int)($clicked[$id] ?? 0) / $sentCount : null,
                'recovered' => 0,
                'revenue' => 0.0,
            ];
        }

        foreach ($credited as $row) {
            $stats[(int)$row['emailId']]['recovered'] = (int)$row['count'];
            $stats[(int)$row['emailId']]['revenue'] = (float)$row['revenue'];
        }

        return $stats;
    }

    /**
     * Sends and clicks since a date from emails that have been deleted, keyed by sequence ID.
     *
     * Deleting an email clears `emailId` on the attempts it made, so getEmailStats() can't count them. Their recoveries
     * keep their sequence, so they still count towards it.
     */
    public function getDeletedEmailStats(DateTime $since): array
    {
        // Starting from the empty `emailId` avoids joining every email sent in the period to its recovery. The status is a
        // range because with `status = 'sent'`, MySQL can read every email ever sent. BETWEEN doesn't help, because MySQL
        // turns it back into `=`. For longer periods, MySQL can still read all the attempts that lost their email, however
        // old they are.
        $rows = (new Query())
            ->select([
                'r.sequenceId',
                'sent' => 'COUNT(DISTINCT [[a.id]])',
                'clicked' => 'COUNT(DISTINCT [[v.attemptId]])',
            ])
            ->from(['a' => Table::ATTEMPTS])
            ->innerJoin(['r' => Table::RECOVERIES], '[[r.id]] = [[a.recoveryId]]')
            ->leftJoin(['v' => Table::VISITS], ['and', '[[v.attemptId]] = [[a.id]]', ['v.result' => 'restored']])
            ->where(['a.emailId' => null])
            ->andWhere(['>=', 'a.status', Attempt::STATUS_SENT])
            ->andWhere(['<=', 'a.status', Attempt::STATUS_SENT])
            ->andWhere(['>=', 'a.sentAt', Db::prepareDateForDb($since)])
            ->andWhere(['not', ['r.sequenceId' => null]])
            ->groupBy(['r.sequenceId'])
            ->all();

        $stats = [];

        foreach ($rows as $row) {
            $stats[(int)$row['sequenceId']] = ['sent' => (int)$row['sent'], 'clicked' => (int)$row['clicked']];
        }

        return $stats;
    }

    /**
     * IDs of the given emails that have been sent at least once, at any time.
     *
     * @param Email[] $emails
     * @return int[]
     */
    public function getSentEmailIds(array $emails): array
    {
        $ids = [];

        // One existence check per email (a sequence has at most five), so each stops at its first sent attempt
        // rather than counting all of them.
        foreach ($emails as $email) {
            if ($email->id && (new Query())->from([Table::ATTEMPTS])->where(['emailId' => $email->id, 'status' => Attempt::STATUS_SENT])->exists()) {
                $ids[] = $email->id;
            }
        }

        return $ids;
    }

    /**
     * IDs of the given sequences that have had at least one cart, at any time.
     */
    public function getUsedSequenceIds(array $sequences): array
    {
        $ids = [];

        // One existence check per sequence, so each stops at its first cart rather than counting the whole history.
        foreach ($sequences as $sequence) {
            if ($sequence->id && (new Query())->from([Table::RECOVERIES])->where(['sequenceId' => $sequence->id])->exists()) {
                $ids[] = $sequence->id;
            }
        }

        return $ids;
    }

    // Lists
    // =========================================================================

    /**
     * One page of the Carts list: carts in recovery, recovered, not recovered, and skipped, newest first by default.
     *
     * Recoveries and skipped carts live in separate tables. Each table, or part of one, is counted and read up to the end
     * of the page on its own, so an index can serve it, and only those rows are merged and sorted again for the page.
     * Merging both tables in full first would read and sort the whole history on every request.
     *
     * @return array{rows: array, total: int}
     */
    public function getCartList(array $filters, int $page = 1, int $pageSize = 50, string $sort = 'abandonedAt', string $direction = 'desc'): array
    {
        $status = $filters['status'] ?? 'all';
        $search = trim((string)($filters['search'] ?? ''));
        $sortDirection = $direction === 'asc' ? SORT_ASC : SORT_DESC;
        $offset = max(0, $page - 1) * $pageSize;
        $parts = [];

        if ($status !== 'skipped') {
            $recoveries = (new Query())
                ->select([
                    'kind' => new Expression("'recovery'"),
                    'r.id', 'r.orderId', 'r.customerId', 'r.sequenceId',
                    'state' => new Expression("CASE WHEN [[r.status]] = 'active' THEN 'recovery' WHEN [[r.status]] = 'recovered' THEN 'recovered' ELSE 'not' END"),
                    'reason' => 'r.endReason',
                    'r.cartTotal', 'r.currency', 'r.abandonedAt',
                ])
                ->from(['r' => Table::RECOVERIES]);

            if (in_array($status, ['recovery', 'recovered', 'not'], true)) {
                $recoveries->andWhere(match ($status) {
                    'recovery' => ['r.status' => Recovery::STATUS_ACTIVE],
                    'recovered' => ['r.status' => Recovery::STATUS_RECOVERED],
                    default => ['r.status' => Recovery::STATUS_ENDED],
                });
            }

            $this->_applyListFilters($recoveries, 'r', $filters);
            $parts['r'] = $recoveries;
        }

        if (in_array($status, ['all', 'skipped'], true)) {
            $skipped = (new Query())
                ->select([
                    'kind' => new Expression("'skipped'"),
                    's.id', 's.orderId', 's.customerId',
                    'sequenceId' => new Expression('NULL'),
                    'state' => new Expression("'skipped'"),
                    'reason' => 's.reason',
                    's.cartTotal', 's.currency', 's.abandonedAt',
                ])
                ->from(['s' => Table::SKIPPED_CARTS]);

            if (!empty($filters['reason'])) {
                $skipped->andWhere(['s.reason' => $filters['reason']]);
            }

            if (!empty($filters['sequenceId'])) {
                $skipped->andWhere('1 = 0');
            }

            $this->_applyListFilters($skipped, 's', $filters);
            $parts['s'] = $skipped;
        }

        $total = 0;

        // A cart skipped because a plugin or module refused its customer has no customer record, so its address
        // comes from the Commerce order, which the skipped cart still points to. Customer emails are stored in lower
        // case, so the order's is lowered to show and sort the same way.
        $email = 'COALESCE([[c.email]], LOWER([[o.email]]))';
        $like = $this->_caseInsensitiveLike();

        // A search matches the customer's email, or the order's for a skipped cart with no customer, so skipped carts
        // without a customer are searched as a part of their own. Matching either email in one condition stops the
        // database from starting with the customers whose email matches, so it would read the whole history with a
        // lookup per row. A recovery always has a customer, so its table only searches the customer's email.
        if ($search !== '' && isset($parts['s'])) {
            $parts['sOrder'] = clone $parts['s'];
        }

        $partEmails = [];
        $limit = $offset + $pageSize;

        foreach ($parts as $key => $part) {
            $alias = $key === 'r' ? 'r' : 's';
            $partEmails[$key] = $email;
            $matched = null;

            // Each column is searched on its own, and each part only joins the table it searches. On MySQL, the
            // plugin's tables and Commerce's can have different collations (common after a Craft 4 upgrade), and
            // comparing the combined value with `LIKE` then fails. The order's email is lowered here too, so searching
            // for the address a row shows finds it.
            if ($search !== '' && $key === 'sOrder') {
                $matched = 'LOWER([[o.email]])';
                $part
                    ->leftJoin(['o' => CommerceTable::ORDERS], '[[o.id]] = [[s.orderId]]')
                    ->andWhere(['s.customerId' => null]);
            } elseif ($search !== '') {
                $matched = '[[c.email]]';
                $part->leftJoin(['c' => Table::CUSTOMERS], "[[c.id]] = [[{$alias}.customerId]]");
            } elseif ($sort === 'customer') {
                // Customers are only joined per table when the search or the sort needs their email.
                $part
                    ->leftJoin(['c' => Table::CUSTOMERS], "[[c.id]] = [[{$alias}.customerId]]")
                    ->leftJoin(['o' => CommerceTable::ORDERS], "[[o.id]] = [[{$alias}.orderId]] AND [[{$alias}.customerId]] IS NULL");
            }

            if ($matched !== null) {
                $partEmails[$key] = $matched;
                $count = (int)(clone $part)->andWhere([$like, $matched, $search])->count();
                $total += $count;

                // How a searched part is read for the page depends on how many carts it matched, as the database can't
                // tell. A part with no matches is left out, and one with a few is read whole, starting from the
                // customers (or orders) whose email matches. A part where many carts match, such as a search for a
                // common domain or the first letter typed, is read in list order until the page is full, as each
                // match is soon found. Reading it from the matching emails would sort every matching cart.
                if ($count === 0) {
                    unset($parts[$key]);

                    continue;
                }

                if ($count <= max($limit, self::CART_SEARCH_WHOLE_LIMIT)) {
                    $part->andWhere([$like, $matched, $search]);

                    continue;
                }

                // A null email never matches either way, but the database only reads the cart table first, in list
                // order, when the condition could also match a missing email.
                $part->andWhere([$like, "COALESCE({$matched}, '')", $search]);

                // The Customer sort orders the part by the page's own expression, so the part keeps the rows the page
                // shows. When the plugin's tables and Commerce's have different collations, MySQL compares that
                // expression in binary, which can order addresses differently from either column. Every row the part
                // keeps has its email in the table it searched, so the other table only gives the expression its type,
                // and is joined on a condition that matches nothing rather than looked up for each row.
                if ($sort === 'customer') {
                    $partEmails[$key] = $email;
                    $part->leftJoin($key === 'sOrder' ? ['c' => Table::CUSTOMERS] : ['o' => CommerceTable::ORDERS], '0 = 1');
                }
            } else {
                $total += (int)(clone $part)->count();
            }

            // The page can only hold rows within the first `offset + pageSize` of each part in the same order.
            $part
                ->orderBy(match ($sort) {
                    'cartTotal' => ["{$alias}.cartTotal" => $sortDirection],
                    'customer' => [$this->_orderEmptyLowest($partEmails[$key], $sortDirection)],
                    default => ["{$alias}.abandonedAt" => $sortDirection],
                } + ["{$alias}.id" => SORT_DESC])
                ->limit($limit);
        }

        if (!$parts) {
            return ['rows' => [], 'total' => $total];
        }

        $union = array_shift($parts);

        foreach ($parts as $part) {
            $union->union($part, true);
        }

        $order = match ($sort) {
            'cartTotal' => ['u.cartTotal' => $sortDirection],
            'customer' => [$this->_orderEmptyLowest($email, $sortDirection)],
            default => ['u.abandonedAt' => $sortDirection],
        };
        $rows = (new Query())
            ->select(['u.*', 'email' => new Expression($email), 'customerUserId' => 'c.userId'])
            ->from(['u' => $union])
            ->leftJoin(['c' => Table::CUSTOMERS], '[[c.id]] = [[u.customerId]]')
            ->leftJoin(['o' => CommerceTable::ORDERS], '[[o.id]] = [[u.orderId]] AND [[u.customerId]] IS NULL')
            ->orderBy($order + ['u.id' => SORT_DESC])
            ->offset($offset)
            ->limit($pageSize)
            ->all();

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Statuses and clicks of each recovery's emails, for the progress bars in lists.
     */
    public function getEmailProgress(array $recoveryIds): array
    {
        if (!$recoveryIds) {
            return [];
        }

        $clicked = (new Query())->select(['attemptId'])->from([Table::VISITS])->where(['recoveryId' => $recoveryIds, 'result' => 'restored'])->column();
        $rows = (new Query())
            ->select(['a.id', 'a.recoveryId', 'a.emailId', 'a.position', 'a.status', 'a.dueAt', 'r.expiresAt'])
            ->from(['a' => Table::ATTEMPTS])
            ->innerJoin(['r' => Table::RECOVERIES], '[[r.id]] = [[a.recoveryId]]')
            ->where(['a.recoveryId' => $recoveryIds])
            ->orderBy(['a.position' => SORT_ASC])
            ->all();

        $progress = [];

        foreach ($rows as $row) {
            $progress[(int)$row['recoveryId']][] = [
                'position' => (int)$row['position'],
                'status' => in_array($row['id'], $clicked) ? 'clicked' : $row['status'],
                'dueAt' => $row['dueAt'],
                // When the recovery period ends. An email due or still waiting then is never sent.
                'expiresAt' => $row['expiresAt'],
                // Null once the email has been deleted from its sequence.
                'emailId' => $row['emailId'] !== null ? (int)$row['emailId'] : null,
            ];
        }

        return $progress;
    }

    /**
     * How many carts each of the Carts screen's sources holds. Pass the list's `since` and `excludeBlockedDomains`
     * filters to count the same carts as a list filtered by them.
     */
    public function getCartCounts(array $filters = []): array
    {
        $filters = array_intersect_key($filters, ['since' => true, 'excludeBlockedDomains' => true]);
        $recoveries = (new Query())->select(['r.status', 'count' => 'COUNT(*)'])->from(['r' => Table::RECOVERIES])->groupBy(['r.status']);
        $skipped = (new Query())->from(['s' => Table::SKIPPED_CARTS]);
        $sequences = (new Query())->select(['r.sequenceId', 'count' => 'COUNT(*)'])->from(['r' => Table::RECOVERIES])->where(['not', ['r.sequenceId' => null]])->groupBy(['r.sequenceId']);

        $this->_applyListFilters($recoveries, 'r', $filters);
        $this->_applyListFilters($skipped, 's', $filters);
        $this->_applyListFilters($sequences, 'r', $filters);

        $recoveries = $recoveries->pairs();
        $skipped = (int)$skipped->count();
        $sequences = $sequences->pairs();
        $active = (int)($recoveries[Recovery::STATUS_ACTIVE] ?? 0);
        $recovered = (int)($recoveries[Recovery::STATUS_RECOVERED] ?? 0);
        $ended = (int)($recoveries[Recovery::STATUS_ENDED] ?? 0);

        return [
            'all' => $active + $recovered + $ended + $skipped,
            'recovery' => $active,
            'recovered' => $recovered,
            'not' => $ended,
            'skipped' => $skipped,
            'sequences' => array_map('intval', $sequences),
        ];
    }

    /**
     * One page of the Customers list, with their carts and recoveries.
     *
     * @return array{rows: array, total: int}
     */
    public function getCustomerList(array $filters, int $page = 1, int $pageSize = 50, string $sort = 'carts', string $direction = 'desc'): array
    {
        $recoveryStats = (new Query())
            ->select([
                'customerId',
                'carts' => 'COUNT(*)',
                'recovered' => "SUM(CASE WHEN [[status]] = 'recovered' THEN 1 ELSE 0 END)",
                'revenue' => "SUM(CASE WHEN [[status]] = 'recovered' THEN [[orderTotal]] ELSE 0 END)",
                'lastAbandoned' => 'MAX([[abandonedAt]])',
                'active' => "SUM(CASE WHEN [[status]] = 'active' THEN 1 ELSE 0 END)",
            ])
            ->from([Table::RECOVERIES])
            ->groupBy(['customerId']);
        $skipStats = (new Query())
            ->select(['customerId', 'skipped' => 'COUNT(*)', 'lastSkipped' => 'MAX([[abandonedAt]])'])
            ->from([Table::SKIPPED_CARTS])
            ->where(['not', ['customerId' => null]])
            ->groupBy(['customerId']);

        $query = (new Query())
            ->from(['c' => Table::CUSTOMERS])
            ->leftJoin(['rs' => $recoveryStats], '[[rs.customerId]] = [[c.id]]')
            ->leftJoin(['ss' => $skipStats], '[[ss.customerId]] = [[c.id]]')
            ->leftJoin(['u' => '{{%users}}'], '[[u.id]] = [[c.userId]]');

        $status = $filters['status'] ?? 'all';

        // Addresses blocked before they ever had a cart only show in the Do Not Email view. Everyone else is listed
        // without carts too, because Keep History For removes old carts but keeps the customer and their status.
        if ($status === 'doNotEmail') {
            $query->andWhere(['c.status' => 'doNotEmail']);
        } else {
            $query->andWhere(['or', ['not', ['c.status' => 'doNotEmail']], ['not', ['rs.customerId' => null]], ['not', ['ss.customerId' => null]]]);

            if (in_array($status, ['active', 'unsubscribed'], true)) {
                $query->andWhere(['c.status' => $status]);
            }
        }

        if ($search = trim((string)($filters['search'] ?? ''))) {
            $like = $this->_caseInsensitiveLike();
            $query->andWhere(['or', [$like, 'c.email', $search], [$like, 'u.fullName', $search]]);
        }

        $cartsExpression = 'COALESCE([[rs.carts]], 0) + COALESCE([[ss.skipped]], 0)';
        $sortColumn = match ($sort) {
            'revenue' => new Expression('COALESCE([[rs.revenue]], 0)'),
            'recovered' => new Expression('COALESCE([[rs.recovered]], 0)'),
            'lastAbandoned' => new Expression('GREATEST(COALESCE([[rs.lastAbandoned]], [[ss.lastSkipped]]), COALESCE([[ss.lastSkipped]], [[rs.lastAbandoned]]))'),
            'customer' => 'c.email',
            default => new Expression($cartsExpression),
        };

        $sortDirection = $direction === 'asc' ? SORT_ASC : SORT_DESC;
        $offset = max(0, $page - 1) * $pageSize;
        $rows = (clone $query)
            ->select([
                'c.id', 'c.email', 'c.status', 'c.statusSource', 'c.statusNote', 'c.statusChangedAt', 'c.userId',
                'name' => 'u.fullName',
                'carts' => new Expression($cartsExpression),
                'recovered' => new Expression('COALESCE([[rs.recovered]], 0)'),
                'revenue' => new Expression('COALESCE([[rs.revenue]], 0)'),
                'active' => new Expression('COALESCE([[rs.active]], 0)'),
                'lastAbandoned' => new Expression('GREATEST(COALESCE([[rs.lastAbandoned]], [[ss.lastSkipped]]), COALESCE([[ss.lastSkipped]], [[rs.lastAbandoned]]))'),
                // Counting in the page query aggregates the history once per request, not again for a separate count.
                'listTotal' => new Expression('COUNT(*) OVER()'),
            ])
            ->orderBy($sortColumn instanceof Expression
                ? [$this->_orderEmptyLowest($sortColumn->expression, $sortDirection), 'c.id' => SORT_DESC]
                : [$sortColumn => $sortDirection, 'c.id' => SORT_DESC])
            ->offset($offset)
            ->limit($pageSize)
            ->all();

        // A page past the end has no row to carry the total, so only then is it counted separately.
        $total = $rows ? (int)$rows[0]['listTotal'] : ($offset ? (int)$query->count() : 0);
        $rows = array_map(static function(array $row): array {
            unset($row['listTotal']);

            return $row;
        }, $rows);

        return ['rows' => $rows, 'total' => $total];
    }

    public function getCustomerCounts(): array
    {
        $withCarts = (new Query())->select(['customerId'])->from([Table::RECOVERIES])
            ->union((new Query())->select(['customerId'])->from([Table::SKIPPED_CARTS])->where(['not', ['customerId' => null]]));

        // The same customers getCustomerList() shows outside the Do Not Email view.
        $counts = (new Query())
            ->select(['status', 'count' => 'COUNT(*)'])
            ->from([Table::CUSTOMERS])
            ->where(['or', ['not', ['status' => 'doNotEmail']], ['id' => $withCarts]])
            ->groupBy(['status'])
            ->pairs();

        return [
            'all' => array_sum(array_map('intval', $counts)),
            'active' => (int)($counts['active'] ?? 0),
            'unsubscribed' => (int)($counts['unsubscribed'] ?? 0),
            'doNotEmail' => (int)(new Query())->from([Table::CUSTOMERS])->where(['status' => 'doNotEmail'])->count(),
        ];
    }

    /**
     * A customer's carts, recoveries and skipped carts together, newest first. Pass a limit to get only the newest,
     * because an address that abandons a cart every few minutes, such as a checkout monitor, can build up tens of
     * thousands within Keep History For.
     */
    public function getCustomerHistory(int $customerId, ?int $limit = null): array
    {
        $recoveries = (new Query())
            ->select(['kind' => new Expression("'recovery'"), 'id', 'orderId', 'sequenceId', 'status', 'reason' => 'endReason', 'cartTotal', 'currency', 'abandonedAt', 'orderTotal'])
            ->from([Table::RECOVERIES])
            ->where(['customerId' => $customerId]);
        $skipped = (new Query())
            ->select(['kind' => new Expression("'skipped'"), 'id', 'orderId', 'sequenceId' => new Expression('NULL'), 'status' => new Expression("'skipped'"), 'reason', 'cartTotal', 'currency', 'abandonedAt', 'orderTotal' => new Expression('NULL')])
            ->from([Table::SKIPPED_CARTS])
            ->where(['customerId' => $customerId]);

        return (new Query())
            ->from(['u' => $recoveries->union($skipped, true)])
            ->orderBy(['abandonedAt' => SORT_DESC, 'id' => SORT_DESC])
            ->limit($limit)
            ->all();
    }

    /**
     * The figures on a customer's record, counted across all their carts. The database adds them up, so a customer
     * with tens of thousands of carts costs no more to show than one with a few, and no list of ids is bound.
     */
    public function getCustomerTotals(int $customerId, DateTime $since): array
    {
        $since = Db::prepareDateForDb($since);
        $recoveries = (new Query())
            ->select([
                'carts' => 'COUNT(*)',
                'recent' => 'SUM(CASE WHEN [[abandonedAt]] >= :since THEN 1 ELSE 0 END)',
                'recovered' => 'SUM(CASE WHEN [[status]] = :recovered THEN 1 ELSE 0 END)',
                'revenue' => 'SUM(CASE WHEN [[status]] = :recovered THEN [[orderTotal]] ELSE 0 END)',
            ])
            ->from([Table::RECOVERIES])
            ->where(['customerId' => $customerId])
            ->addParams([':since' => $since, ':recovered' => Recovery::STATUS_RECOVERED])
            ->one();
        $skipped = (new Query())
            ->select([
                'carts' => 'COUNT(*)',
                'recent' => 'SUM(CASE WHEN [[abandonedAt]] >= :since THEN 1 ELSE 0 END)',
                'contactLimit' => 'SUM(CASE WHEN [[abandonedAt]] >= :since AND [[reason]] = :contactLimit THEN 1 ELSE 0 END)',
            ])
            ->from([Table::SKIPPED_CARTS])
            ->where(['customerId' => $customerId])
            ->addParams([':since' => $since, ':contactLimit' => SkippedCart::REASON_CONTACT_LIMIT])
            ->one();

        // The customer's emails by status, with how many of each were clicked through to the cart.
        $clicks = (new Query())
            ->select(['v.attemptId'])
            ->distinct()
            ->from(['v' => Table::VISITS])
            ->innerJoin(['r' => Table::RECOVERIES], '[[r.id]] = [[v.recoveryId]]')
            ->where(['r.customerId' => $customerId, 'v.result' => 'restored']);
        $emails = (new Query())
            ->select(['a.status', 'attempts' => 'COUNT(*)', 'clicked' => 'COUNT([[c.attemptId]])'])
            ->from(['a' => Table::ATTEMPTS])
            ->innerJoin(['r' => Table::RECOVERIES], '[[r.id]] = [[a.recoveryId]]')
            ->leftJoin(['c' => $clicks], '[[c.attemptId]] = [[a.id]]')
            ->where(['r.customerId' => $customerId])
            ->groupBy(['a.status'])
            ->all();
        $sent = 0;
        $clicked = 0;

        // A clicked email counts as sent whatever its status, as getEmailProgress() marks it.
        foreach ($emails as $row) {
            $sent += $row['status'] === Attempt::STATUS_SENT ? (int)$row['attempts'] : (int)$row['clicked'];
            $clicked += (int)$row['clicked'];
        }

        // Finished carts that were emailed, those the customer clicked through, and those of them that were recovered,
        // for "Clicks but rarely buys". It counts carts, not emails, because a customer can click several emails for
        // one cart and then buy it. Recoveries still sending emails are left out, since their carts haven't gone unbought.
        $finished = (new Query())
            ->select([
                'emailed' => 'COUNT(DISTINCT [[a.recoveryId]])',
                'clicked' => 'COUNT(DISTINCT CASE WHEN [[c.attemptId]] IS NOT NULL THEN [[a.recoveryId]] END)',
                'clickedRecovered' => 'COUNT(DISTINCT CASE WHEN [[c.attemptId]] IS NOT NULL AND [[r.status]] = :recovered THEN [[a.recoveryId]] END)',
            ])
            ->from(['a' => Table::ATTEMPTS])
            ->innerJoin(['r' => Table::RECOVERIES], '[[r.id]] = [[a.recoveryId]]')
            ->leftJoin(['c' => $clicks], '[[c.attemptId]] = [[a.id]]')
            ->where(['r.customerId' => $customerId, 'r.status' => [Recovery::STATUS_RECOVERED, Recovery::STATUS_ENDED]])
            ->andWhere(['or', ['a.status' => Attempt::STATUS_SENT], ['not', ['c.attemptId' => null]]])
            ->addParams([':recovered' => Recovery::STATUS_RECOVERED])
            ->one();

        return [
            'carts' => (int)$recoveries['carts'] + (int)$skipped['carts'],
            'recentCarts' => (int)$recoveries['recent'] + (int)$skipped['recent'],
            'recovered' => (int)$recoveries['recovered'],
            'revenue' => (float)$recoveries['revenue'],
            'recentContactLimitSkips' => (int)$skipped['contactLimit'],
            'sent' => $sent,
            'clicked' => $clicked,
            'finishedEmailedCarts' => (int)$finished['emailed'],
            'finishedClickedCarts' => (int)$finished['clicked'],
            'finishedClickedCartsRecovered' => (int)$finished['clickedRecovered'],
        ];
    }


    // Overview
    // =========================================================================

    public function getRightNow(): array
    {
        $active = (new Query())
            ->select(['count' => 'COUNT(*)', 'value' => 'SUM([[cartTotal]])'])
            ->from([Table::RECOVERIES])
            ->where(['status' => Recovery::STATUS_ACTIVE])
            ->one();
        $scheduled = (new Query())
            ->from(['a' => Table::ATTEMPTS])
            ->innerJoin(['r' => Table::RECOVERIES], '[[r.id]] = [[a.recoveryId]]')
            ->where(['a.status' => Attempt::STATUS_SCHEDULED, 'r.status' => Recovery::STATUS_ACTIVE])
            // An email deleted from its sequence is cancelled once it's due, never sent.
            ->andWhere(['not', ['a.emailId' => null]])
            ->andWhere(['<=', 'a.dueAt', Db::prepareDateForDb(new DateTime('+24 hours'))])
            // An email due when the recovery period ends, or later, is never sent, and neither is one still waiting
            // once that period is over.
            ->andWhere('[[a.dueAt]] < [[r.expiresAt]]')
            ->andWhere(['>', 'r.expiresAt', Db::prepareDateForDb(new DateTime())])
            ->count();
        $failed = (new Query())
            ->from([Table::ATTEMPTS])
            ->where(['status' => Attempt::STATUS_FAILED])
            ->andWhere(['>=', 'dateUpdated', Db::prepareDateForDb(new DateTime('-7 days'))])
            ->count();

        return [
            'inRecovery' => (int)$active['count'],
            'value' => (float)$active['value'],
            'scheduled' => (int)$scheduled,
            'failed' => (int)$failed,
        ];
    }

    /**
     * Headline numbers for a period and the one before it.
     */
    public function getSummary(DateTime $start, DateTime $end): array
    {
        $recoveries = (new Query())
            ->select([
                'entered' => 'COUNT(*)',
                'recovered' => "SUM(CASE WHEN [[status]] = 'recovered' THEN 1 ELSE 0 END)",
                'revenue' => "SUM(CASE WHEN [[status]] = 'recovered' THEN [[orderTotal]] ELSE 0 END)",
                'firstOrders' => "SUM(CASE WHEN [[status]] = 'recovered' AND [[isFirstOrder]] = TRUE THEN 1 ELSE 0 END)",
                'clicked' => "SUM(CASE WHEN [[status]] = 'recovered' AND [[clickedBeforeOrder]] = TRUE THEN 1 ELSE 0 END)",
                'value' => 'SUM([[cartTotal]])',
            ])
            ->from([Table::RECOVERIES])
            ->where(['>=', 'abandonedAt', Db::prepareDateForDb($start)])
            ->andWhere(['<', 'abandonedAt', Db::prepareDateForDb($end)])
            ->one();
        // Carts from blocked domains are usually bots or test orders, so they stay out of the Overview's totals.
        $skipped = (new Query())
            ->select([
                'count' => "SUM(CASE WHEN [[reason]] = :blocked THEN 0 ELSE 1 END)",
                'value' => "SUM(CASE WHEN [[reason]] = :blocked THEN 0 ELSE [[cartTotal]] END)",
                'blocked' => "SUM(CASE WHEN [[reason]] = :blocked THEN 1 ELSE 0 END)",
            ])
            ->from([Table::SKIPPED_CARTS])
            ->where(['>=', 'abandonedAt', Db::prepareDateForDb($start)])
            ->andWhere(['<', 'abandonedAt', Db::prepareDateForDb($end)])
            ->addParams([':blocked' => SkippedCart::REASON_BLOCKED_DOMAIN])
            ->one();
        // The sent email is looked for in the SELECT on purpose. As a condition in the WHERE, MySQL can turn it into a join
        // that first lists every recovery ever emailed, which it does for longer periods on large stores. Here it only
        // checks the period's recoveries, and stops at each one's first sent email. SUM gives null when the period has no
        // recoveries.
        $emailed = (int)(new Query())
            ->select([
                'emailed' => 'SUM(CASE WHEN EXISTS (SELECT * FROM ' . Table::ATTEMPTS . ' [[a]] WHERE [[a.recoveryId]] = [[r.id]] AND [[a.status]] = :sent) THEN 1 ELSE 0 END)',
            ])
            ->from(['r' => Table::RECOVERIES])
            ->where(['>=', 'r.abandonedAt', Db::prepareDateForDb($start)])
            ->andWhere(['<', 'r.abandonedAt', Db::prepareDateForDb($end)])
            ->addParams([':sent' => Attempt::STATUS_SENT])
            ->scalar();
        $clickedCarts = (int)(new Query())
            ->from(['r' => Table::RECOVERIES])
            ->where(['>=', 'r.abandonedAt', Db::prepareDateForDb($start)])
            ->andWhere(['<', 'r.abandonedAt', Db::prepareDateForDb($end)])
            ->andWhere(['exists', (new Query())->from(['v' => Table::VISITS])->where('[[v.recoveryId]] = [[r.id]]')->andWhere(['v.result' => 'restored'])])
            ->count();
        $emailsSent = (int)(new Query())
            ->from([Table::ATTEMPTS])
            ->where(['status' => Attempt::STATUS_SENT])
            ->andWhere(['>=', 'sentAt', Db::prepareDateForDb($start)])
            ->andWhere(['<', 'sentAt', Db::prepareDateForDb($end)])
            ->count();

        $entered = (int)$recoveries['entered'];
        $recovered = (int)$recoveries['recovered'];
        $revenue = (float)$recoveries['revenue'];

        return [
            'abandoned' => $entered + (int)$skipped['count'],
            'abandonedValue' => (float)$recoveries['value'] + (float)$skipped['value'],
            'skipped' => (int)$skipped['count'],
            'blockedDomains' => (int)$skipped['blocked'],
            'entered' => $entered,
            'emailed' => $emailed,
            'clicked' => $clickedCarts,
            'recovered' => $recovered,
            'revenue' => $revenue,
            'firstOrders' => (int)$recoveries['firstOrders'],
            'recoveredAfterClick' => (int)$recoveries['clicked'],
            'emailsSent' => $emailsSent,
            'rate' => $emailed ? $recovered / $emailed : 0,
            'revenuePerEmail' => $emailsSent ? $revenue / $emailsSent : 0,
            'averageOrder' => $recovered ? $revenue / $recovered : 0,
        ];
    }

    /**
     * Recovered revenue per day for the chart, keyed by Y-m-d with every day in the range present.
     */
    public function getDailyRevenue(DateTime $start, DateTime $end): array
    {
        $timezone = new \DateTimeZone(\Craft::$app->getTimeZone());
        $days = [];

        for ($day = (clone $start)->setTimezone($timezone)->setTime(0, 0); $day < $end; $day->modify('+1 day')) {
            $days[$day->format('Y-m-d')] = 0.0;
        }

        if ($start >= $end) {
            return $days;
        }

        // Group by local day using the PHP timezone offsets, including clock changes on servers without SQL timezone tables.
        $until = $end->getTimestamp();
        $segments = $timezone->getTransitions($start->getTimestamp(), $until) ?: [
            ['ts' => $start->getTimestamp(), 'offset' => $timezone->getOffset($start)],
        ];

        foreach ($segments as $index => $segment) {
            $offset = (int)$segment['offset'];
            $dayExpression = new Expression("DATE([[recoveredAt]] + INTERVAL '$offset' SECOND)");
            $totals = (new Query())
                ->select(['day' => $dayExpression, 'total' => 'SUM([[orderTotal]])'])
                ->from([Table::RECOVERIES])
                ->where(['status' => Recovery::STATUS_RECOVERED])
                ->andWhere(['>=', 'recoveredAt', gmdate('Y-m-d H:i:s', $segment['ts'])])
                ->andWhere(['<', 'recoveredAt', gmdate('Y-m-d H:i:s', $segments[$index + 1]['ts'] ?? $until)])
                ->groupBy([$dayExpression])
                ->pairs();

            foreach ($totals as $date => $total) {
                if (isset($days[$date])) {
                    $days[$date] += (float)$total;
                }
            }
        }

        return $days;
    }

    public function getOutcomeReasons(DateTime $start, DateTime $end): array
    {
        $ended = (new Query())
            ->select(['reason' => 'endReason', 'count' => 'COUNT(*)'])
            ->from([Table::RECOVERIES])
            ->where(['status' => Recovery::STATUS_ENDED])
            ->andWhere(['>=', 'abandonedAt', Db::prepareDateForDb($start)])
            ->andWhere(['<', 'abandonedAt', Db::prepareDateForDb($end)])
            ->groupBy(['endReason'])
            ->pairs();
        $skipped = (new Query())
            ->select(['reason', 'count' => 'COUNT(*)'])
            ->from([Table::SKIPPED_CARTS])
            ->where(['>=', 'abandonedAt', Db::prepareDateForDb($start)])
            ->andWhere(['<', 'abandonedAt', Db::prepareDateForDb($end)])
            ->andWhere(['not', ['reason' => SkippedCart::REASON_BLOCKED_DOMAIN]])
            ->groupBy(['reason'])
            ->pairs();
        // Recoveries that ran out after an email failed, so a failure, not the customer, ended them.
        $failed = (int)(new Query())
            ->from(['r' => Table::RECOVERIES])
            ->where(['r.status' => Recovery::STATUS_ENDED, 'r.endReason' => [Recovery::END_FINISHED, Recovery::END_EXPIRED]])
            ->andWhere(['>=', 'r.abandonedAt', Db::prepareDateForDb($start)])
            ->andWhere(['<', 'r.abandonedAt', Db::prepareDateForDb($end)])
            ->andWhere(['exists', (new Query())->from(['a' => Table::ATTEMPTS])->where('[[a.recoveryId]] = [[r.id]]')->andWhere(['a.status' => Attempt::STATUS_FAILED])])
            ->count();

        return ['ended' => array_map('intval', $ended), 'skipped' => array_map('intval', $skipped), 'failed' => $failed];
    }

    /**
     * The latest recovered carts. `currency` is the cart's, and `orderCurrency` the recovering order's, which can
     * differ when the customer bought from another store. It's null once Commerce has deleted the order. `accountId`
     * is the customer's user ID while they have an account, and null for guests, who can still have an inactive user.
     */
    public function getRecentRecoveries(int $limit = 6): array
    {
        $rows = (new Query())
            ->select(['r.id', 'r.orderTotal', 'r.currency', 'orderCurrency' => 'o.currency', 'r.recoveredAt', 'r.isFirstOrder', 'r.creditedAttemptId', 'r.clickedBeforeOrder', 'r.couponCode', 'c.email', 'c.userId', 'name' => 'u.fullName', 'subject' => 'a.subject'])
            ->from(['r' => Table::RECOVERIES])
            ->leftJoin(['o' => CommerceTable::ORDERS], '[[o.id]] = [[r.recoveredOrderId]]')
            ->leftJoin(['c' => Table::CUSTOMERS], '[[c.id]] = [[r.customerId]]')
            ->leftJoin(['u' => '{{%users}}'], '[[u.id]] = [[c.userId]]')
            ->leftJoin(['a' => Table::ATTEMPTS], '[[a.id]] = [[r.creditedAttemptId]]')
            ->where(['r.status' => Recovery::STATUS_RECOVERED])
            ->orderBy(['r.recoveredAt' => SORT_DESC])
            ->limit($limit)
            ->all();

        $userIds = array_values(array_unique(array_filter(array_column($rows, 'userId'))));
        $users = $userIds ? User::find()->id($userIds)->status(null)->with(['photo'])->indexBy('id')->all() : [];

        return array_map(static function(array $row) use ($users): array {
            $user = $users[$row['userId']] ?? null;
            $photo = $user?->getPhoto();
            unset($row['userId']);

            return $row + [
                'accountId' => Avatar::accountId($user),
                'photoUrl' => $photo ? Craft::$app->getAssets()->getThumbUrl($photo, 64, iconFallback: false) : null,
            ];
        }, $rows);
    }

    public function countFrequentAbandoners(DateTime $since, int $minimum = 3): int
    {
        $recoveries = (new Query())->select(['customerId'])->from([Table::RECOVERIES])->where(['>=', 'abandonedAt', Db::prepareDateForDb($since)]);
        $skipped = (new Query())->select(['customerId'])->from([Table::SKIPPED_CARTS])->where(['>=', 'abandonedAt', Db::prepareDateForDb($since)])->andWhere(['not', ['customerId' => null]])->andWhere(['not', ['reason' => SkippedCart::REASON_BLOCKED_DOMAIN]]);

        return (int)(new Query())
            ->from(['x' => $recoveries->union($skipped, true)])
            ->groupBy(['customerId'])
            ->having(['>=', 'COUNT(*)', $minimum])
            ->count();
    }

    /**
     * Incomplete Commerce carts with an email address in a period: what emails could have reached, before any are sent.
     */
    public function getOpportunity(DateTime $since): array
    {
        $carts = \craft\commerce\elements\Order::find()
            ->isCompleted(false)
            ->hasLineItems(true)
            ->dateUpdated('>= ' . $since->format(DATE_ATOM))
            ->status(null);
        $withEmail = (clone $carts)->email(':notempty:');

        return [
            'carts' => (int)$carts->count(),
            'value' => (float)$carts->sum('[[commerce_orders.totalPrice]]'),
            'withEmail' => (int)$withEmail->count(),
        ];
    }

    // Private Methods
    // =========================================================================

    /**
     * The `LIKE` operator for list searches, matched regardless of letter case as Craft's own searches are. PostgreSQL's
     * `LIKE` is case-sensitive, so it needs `ILIKE`. MySQL's default collations already ignore case, and MySQL has no
     * `ILIKE`.
     */
    private function _caseInsensitiveLike(): string
    {
        return Craft::$app->getDb()->getIsPgsql() ? 'ilike' : 'like';
    }

    /**
     * Sorts a list by an expression that some rows have no value for, such as a customer with no carts. Those rows come
     * after the others when the highest comes first, and before them the other way round. MySQL does that by itself, but
     * PostgreSQL does the opposite.
     */
    private function _orderEmptyLowest(string $expression, int $direction): Expression
    {
        $order = $direction === SORT_ASC ? 'ASC' : 'DESC';

        if (Craft::$app->getDb()->getIsPgsql()) {
            $order .= $direction === SORT_ASC ? ' NULLS FIRST' : ' NULLS LAST';
        }

        return new Expression("{$expression} {$order}");
    }

    private function _applyListFilters(Query $query, string $alias, array $filters): void
    {
        if (!empty($filters['sequenceId']) && $alias === 'r') {
            $query->andWhere(["{$alias}.sequenceId" => (int)$filters['sequenceId']]);
        }

        if (!empty($filters['customerId'])) {
            $query->andWhere(["{$alias}.customerId" => (int)$filters['customerId']]);
        }

        if (!empty($filters['since'])) {
            $query->andWhere(['>=', "{$alias}.abandonedAt", Db::prepareDateForDb($filters['since'])]);
        }

        // The Overview leaves carts from blocked domains out of its figures, so a list matching them does too.
        if (!empty($filters['excludeBlockedDomains']) && $alias === 's') {
            $query->andWhere(['not', ["{$alias}.reason" => SkippedCart::REASON_BLOCKED_DOMAIN]]);
        }
    }
}
