<?php
namespace verbb\abandonedcart\controllers;

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\EmailTemplate;
use verbb\abandonedcart\services\EmailRenderer;

use Craft;
use craft\db\Query;
use craft\helpers\FileHelper;

use yii\web\NotFoundHttpException;
use yii\web\Response;

class EmailTemplatesController extends BaseAdminController
{
    // Public Methods
    // =========================================================================

    public function actionIndex(): Response
    {
        $usage = (new Query())
            ->select(['emailTemplateId', 'count' => 'COUNT(*)'])
            ->from([Table::EMAILS])
            ->groupBy(['emailTemplateId'])
            ->all();

        // Emails without a template use the default, so they count towards it.
        $counts = ['' => 0];

        foreach ($usage as $row) {
            $counts[$row['emailTemplateId'] ?? ''] = (int)$row['count'];
        }

        $default = AbandonedCart::$plugin->getEmailTemplates()->getDefaultTemplate();

        return $this->renderTemplate('abandoned-cart/email-templates/index', [
            'templates' => AbandonedCart::$plugin->getEmailTemplates()->getAllTemplates(),
            'usage' => $counts,
            'defaultId' => $default?->id,
        ]);
    }

    public function actionEdit(?int $templateId = null, ?EmailTemplate $template = null): Response
    {
        if (!$template) {
            $template = $templateId ? AbandonedCart::$plugin->getEmailTemplates()->getTemplateById($templateId) : new EmailTemplate();

            if (!$template) {
                throw new NotFoundHttpException('Email template not found');
            }
        }

        $default = AbandonedCart::$plugin->getEmailTemplates()->getDefaultTemplate();

        return $this->renderTemplate('abandoned-cart/email-templates/_edit', [
            'template' => $template,
            'isNew' => !$template->id,
            // After a failed save, `$template` holds what was posted, so its own `isDefault` may not be saved yet.
            'isCurrentDefault' => $default && $default->id === $template->id,
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();

        $templates = AbandonedCart::$plugin->getEmailTemplates();
        $id = $this->request->getBodyParam('templateId');
        $template = $id ? $templates->getTemplateById((int)$id) : new EmailTemplate();

        if (!$template) {
            throw new NotFoundHttpException('Email template not found');
        }

        $template->name = $this->request->getBodyParam('name');
        $template->handle = $this->request->getBodyParam('handle');
        $template->htmlTemplate = trim((string)$this->request->getBodyParam('htmlTemplate')) ?: null;
        $template->textTemplate = trim((string)$this->request->getBodyParam('textTemplate')) ?: null;
        $template->isDefault = (bool)$this->request->getBodyParam('isDefault', $template->isDefault);
        $copy = !$template->id && ($template->htmlTemplate || $template->textTemplate) && $this->request->getBodyParam('copyTemplates');

        if (!$templates->saveTemplate($template)) {
            return $this->asModelFailure($template, Craft::t('abandoned-cart', 'Couldn’t save email template.'), 'template');
        }

        if ($copy) {
            $this->_copyBundledTemplates($template);
        }

        return $this->asModelSuccess($template, Craft::t('abandoned-cart', 'Email template saved.'), 'template');
    }

    public function actionMakeDefault(): ?Response
    {
        $this->requirePostRequest();

        $templates = AbandonedCart::$plugin->getEmailTemplates();
        $template = $templates->getTemplateById((int)$this->request->getRequiredBodyParam('id'));

        if (!$template) {
            throw new NotFoundHttpException('Email template not found');
        }

        $template->isDefault = true;

        if (!$templates->saveTemplate($template)) {
            return $this->asFailure($template->getFirstError('isDefault') ?? Craft::t('abandoned-cart', 'Couldn’t save email template.'));
        }

        return $this->asSuccess(Craft::t('abandoned-cart', '“{name}” is now the default template.', ['name' => $template->name]));
    }

    public function actionDelete(): ?Response
    {
        $this->requirePostRequest();

        $templates = AbandonedCart::$plugin->getEmailTemplates();
        $template = $templates->getTemplateById((int)$this->request->getRequiredBodyParam('id'));

        if (!$template || !$templates->deleteTemplate($template)) {
            return $this->asFailure($template?->getFirstError('isDefault') ?? Craft::t('abandoned-cart', 'Couldn’t delete email template.'));
        }

        return $this->asSuccess(Craft::t('abandoned-cart', 'Email template deleted.'));
    }


    // Private Methods
    // =========================================================================

    private function _copyBundledTemplates(EmailTemplate $template): void
    {
        $source = Craft::getAlias('@verbb/abandonedcart/templates/_special/email');
        $siteTemplates = Craft::$app->getPath()->getSiteTemplatesPath();
        $general = Craft::$app->getConfig()->getGeneral();

        // Craft finds a template by its exact name first, then by trying each of these extensions in turn.
        $extensions = $general->defaultTemplateExtensions;
        $targets = [
            'html.twig' => $template->htmlTemplate,
            'text.twig' => $template->textTemplate,
        ];

        foreach ($targets as $file => $path) {
            $path = trim((string)$path, '/');

            if ($path === '') {
                continue;
            }

            // Leave a template someone has already written alone, whatever its extension. A `.twig` copy beside their
            // `.html` file would be found first and quietly replace it. Only the root folder matters: a site's own
            // folder is checked before the root, so a copy can't hide a file there.
            if ($this->_hasTemplateFile($siteTemplates . '/' . $path, $extensions, $general->indexTemplateFilenames)) {
                continue;
            }

            // Keep a template extension given in the path, otherwise add the site's first one so the path as entered
            // finds the copy. With no extensions set, Craft only tries the exact name, so the path is used as it is.
            $extension = pathinfo($path, PATHINFO_EXTENSION);

            if ($extensions && $extension !== 'twig' && !in_array($extension, $extensions, true)) {
                $path .= '.' . $extensions[0];
            }

            $destination = $siteTemplates . '/' . $path;

            // Never overwrite a file, even one Craft wouldn't use for this path.
            if (is_file($destination)) {
                continue;
            }

            FileHelper::createDirectory(dirname($destination));
            copy($source . '/' . $file, $destination);
        }
    }

    /**
     * Returns whether the root templates folder, where copies are written, already has a file Craft would use for this
     * path. It tries the same files as Craft, in its order: the exact name, each extension, then each index file.
     */
    private function _hasTemplateFile(string $base, array $extensions, array $indexFilenames): bool
    {
        $candidates = [$base];

        foreach ($extensions as $extension) {
            $candidates[] = $base . '.' . $extension;
        }

        foreach ($indexFilenames as $filename) {
            foreach ($extensions as $extension) {
                $candidates[] = $base . '/' . $filename . '.' . $extension;
            }
        }

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return true;
            }
        }

        return false;
    }
}
