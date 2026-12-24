<?php

declare(strict_types=1);

namespace SDS\Controllers;

use SDS\Core\CSRF;
use SDS\Models\LabelTemplate;

class LabelTemplateController
{
    public function index(): void
    {
        if (!can_read('label_templates')) {
            $_SESSION['_flash']['error'] = 'You do not have permission to access Label Templates.';
            redirect('/');
        }

        $templates = LabelTemplate::all();

        view('label-templates/index', [
            'pageTitle'  => 'Label Templates',
            'templates'  => array_values(array_filter($templates, static fn(array $t): bool => !LabelTemplate::isArchived($t))),
            'archived'   => array_values(array_filter($templates, [LabelTemplate::class, 'isArchived'])),
            'canArchive' => LabelTemplate::canArchive(),
            'canEdit'    => can_edit('label_templates'),
        ]);
    }

    public function create(): void
    {
        if (!can_edit('label_templates')) {
            $_SESSION['_flash']['error'] = 'You do not have permission to manage label templates.';
            redirect('/label-templates');
        }

        view('label-templates/edit', [
            'pageTitle'  => 'Create Label Template',
            'template'   => null,
            'fieldTypes' => LabelTemplate::fieldTypes(),
        ]);
    }

    public function store(): void
    {
        if (!can_edit('label_templates')) {
            $_SESSION['_flash']['error'] = 'You do not have permission to manage label templates.';
            redirect('/label-templates');
        }
        CSRF::validateRequest();

        $data = $this->validateInput();
        if ($data === null) {
            redirect('/label-templates/create');
            return;
        }

        LabelTemplate::create($data);
        $_SESSION['_flash']['success'] = 'Label template created.';
        redirect('/label-templates');
    }

    public function edit(string $id): void
    {
        if (!can_read('label_templates')) {
            $_SESSION['_flash']['error'] = 'You do not have permission to access Label Templates.';
            redirect('/');
        }

        $template = LabelTemplate::findById((int) $id);
        if (!$template) {
            $_SESSION['_flash']['error'] = 'Template not found.';
            redirect('/label-templates');
            return;
        }

        // The editor shows one statements field in place of the old hazard
        // and precautionary fields (as the label prints), so saving keeps it.
        $merged = LabelTemplate::mergeStatementFields($template);
        if ($merged !== null) {
            $template['field_layout'] = json_encode($merged);
        }

        view('label-templates/edit', [
            'pageTitle'  => 'Edit Label Template',
            'template'   => $template,
            'fieldTypes' => LabelTemplate::fieldTypes(),
        ]);
    }

    public function update(string $id): void
    {
        if (!can_edit('label_templates')) {
            $_SESSION['_flash']['error'] = 'You do not have permission to manage label templates.';
            redirect('/label-templates');
        }
        CSRF::validateRequest();

        $template = LabelTemplate::findById((int) $id);
        if (!$template) {
            $_SESSION['_flash']['error'] = 'Template not found.';
            redirect('/label-templates');
            return;
        }

        $data = $this->validateInput();
        if ($data === null) {
            redirect('/label-templates/' . $id . '/edit');
            return;
        }

        LabelTemplate::update((int) $id, $data);
        $_SESSION['_flash']['success'] = 'Label template updated.';
        // The Mexico / South America label finds its template by the name
        // OL835 (SpanishLabel::isTemplate(); review 2026-12-18).
        if (\SDS\Services\SpanishLabel::isTemplate($template) && !\SDS\Services\SpanishLabel::isTemplate($data)) {
            $_SESSION['_flash']['warning'] = 'This template is no longer named ' . \SDS\Services\SpanishLabel::TEMPLATE_NAME
                . ': the Mexico / South America (Spanish) box on GHS Labels shows only for the template named ' . \SDS\Services\SpanishLabel::TEMPLATE_NAME
                . '. Rename it back to keep that label.';
        }
        redirect('/label-templates');
    }

    public function setDefault(string $id): void
    {
        if (!can_edit('label_templates')) {
            $_SESSION['_flash']['error'] = 'You do not have permission to manage label templates.';
            redirect('/label-templates');
        }
        CSRF::validateRequest();

        $template = LabelTemplate::findById((int) $id);
        if (!$template) {
            $_SESSION['_flash']['error'] = 'Template not found.';
            redirect('/label-templates');
            return;
        }

        if (LabelTemplate::isArchived($template)) {
            $_SESSION['_flash']['error'] = '"' . $template['name'] . '" is archived. Restore it first.';
            redirect('/label-templates');
            return;
        }

        LabelTemplate::setDefault((int) $id);
        $_SESSION['_flash']['success'] = 'Default label template set to "' . $template['name'] . '".';
        redirect('/label-templates');
    }

    /**
     * POST /label-templates/{id}/archive: GHS Labels no longer offers the
     * template; it stays on this page under Archived, with Restore (owner,
     * 2026-12-23). The last one in use cannot be archived. Archiving the
     * default makes another one the default.
     */
    public function archive(string $id): void
    {
        if (!can_edit('label_templates')) {
            $_SESSION['_flash']['error'] = 'You do not have permission to manage label templates.';
            redirect('/label-templates');
        }
        CSRF::validateRequest();

        $template = LabelTemplate::findById((int) $id);
        if (!$template) {
            $_SESSION['_flash']['error'] = 'Template not found.';
            redirect('/label-templates');
            return;
        }
        if (!LabelTemplate::canArchive()) {
            $_SESSION['_flash']['error'] = 'Archiving needs migration 079: run update.sh.';
            redirect('/label-templates');
            return;
        }
        if (LabelTemplate::isArchived($template)) {
            redirect('/label-templates');
            return;
        }
        if (count(LabelTemplate::active()) <= 1) {
            $_SESSION['_flash']['error'] = '"' . $template['name'] . '" is the only template in use, so it cannot be archived: GHS Labels would have none.';
            redirect('/label-templates');
            return;
        }

        LabelTemplate::archive((int) $id);
        $message = '"' . $template['name'] . '" is archived. GHS Labels no longer offers it.';
        $default = LabelTemplate::getDefault();
        if (!empty($template['is_default']) && $default !== null) {
            $message .= ' The default is now "' . $default['name'] . '".';
        }
        $_SESSION['_flash']['success'] = $message;
        if (\SDS\Services\SpanishLabel::isTemplate($template)) {
            $_SESSION['_flash']['warning'] = 'The Mexico / South America (Spanish) label prints on ' . \SDS\Services\SpanishLabel::TEMPLATE_NAME
                . ', so it cannot be printed until this template is restored.';
        }
        redirect('/label-templates');
    }

    /** POST /label-templates/{id}/restore: GHS Labels offers an archived template again, with its layout as it was. */
    public function restore(string $id): void
    {
        if (!can_edit('label_templates')) {
            $_SESSION['_flash']['error'] = 'You do not have permission to manage label templates.';
            redirect('/label-templates');
        }
        CSRF::validateRequest();

        $template = LabelTemplate::findById((int) $id);
        if (!$template) {
            $_SESSION['_flash']['error'] = 'Template not found.';
            redirect('/label-templates');
            return;
        }

        if (LabelTemplate::isArchived($template)) {
            LabelTemplate::restore((int) $id);
            $_SESSION['_flash']['success'] = '"' . $template['name'] . '" is restored. GHS Labels offers it again.';
        }
        redirect('/label-templates');
    }

    public function delete(string $id): void
    {
        if (!can_edit('label_templates')) {
            $_SESSION['_flash']['error'] = 'You do not have permission to manage label templates.';
            redirect('/label-templates');
        }
        CSRF::validateRequest();

        $template = LabelTemplate::findById((int) $id);
        if (!$template) {
            $_SESSION['_flash']['error'] = 'Template not found.';
            redirect('/label-templates');
            return;
        }

        // As archive(): GHS Labels keeps a template while there are any.
        if (!LabelTemplate::isArchived($template) && count(LabelTemplate::active()) <= 1 && count(LabelTemplate::all()) > 1) {
            $_SESSION['_flash']['error'] = '"' . $template['name'] . '" is the only template in use, so it cannot be deleted: GHS Labels would have none. Restore an archived template first.';
            redirect('/label-templates');
            return;
        }

        LabelTemplate::delete((int) $id);
        // If the deleted template was the default, promote another so the
        // labels page always has a default to pre-select.
        LabelTemplate::ensureDefaultExists();
        $_SESSION['_flash']['success'] = 'Label template deleted.';
        redirect('/label-templates');
    }

    private function validateInput(): ?array
    {
        $name = trim($_POST['name'] ?? '');
        if ($name === '') {
            $_SESSION['_flash']['error'] = 'Template name is required.';
            return null;
        }

        $labelWidth  = (float) ($_POST['label_width'] ?? 0);
        $labelHeight = (float) ($_POST['label_height'] ?? 0);
        if ($labelWidth <= 0 || $labelHeight <= 0) {
            $_SESSION['_flash']['error'] = 'Label width and height must be positive.';
            return null;
        }

        $fieldLayout = $_POST['field_layout'] ?? '{}';
        $decoded = json_decode($fieldLayout, true);
        if ($decoded === null) {
            $_SESSION['_flash']['error'] = 'Invalid field layout data.';
            return null;
        }

        return [
            'name'              => $name,
            'description'       => trim($_POST['description'] ?? ''),
            'label_width'       => $labelWidth,
            'label_height'      => $labelHeight,
            'cols'              => max(1, (int) ($_POST['cols'] ?? 1)),
            'rows'              => max(1, (int) ($_POST['rows'] ?? 1)),
            'margin_left'       => (float) ($_POST['margin_left'] ?? 0),
            'margin_top'        => (float) ($_POST['margin_top'] ?? 0),
            'h_spacing'         => (float) ($_POST['h_spacing'] ?? 0),
            'v_spacing'         => (float) ($_POST['v_spacing'] ?? 0),
            'default_font_size' => max(6.0, (float) ($_POST['default_font_size'] ?? 7.0)),
            'field_layout'      => json_encode($decoded),
        ];
    }
}
