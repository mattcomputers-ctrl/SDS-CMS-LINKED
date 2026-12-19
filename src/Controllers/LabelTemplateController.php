<?php

declare(strict_types=1);

namespace SDS\Controllers;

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
            'pageTitle' => 'Label Templates',
            'templates' => $templates,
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

        $template = LabelTemplate::findById((int) $id);
        if (!$template) {
            $_SESSION['_flash']['error'] = 'Template not found.';
            redirect('/label-templates');
            return;
        }

        LabelTemplate::setDefault((int) $id);
        $_SESSION['_flash']['success'] = 'Default label template set to "' . $template['name'] . '".';
        redirect('/label-templates');
    }

    public function delete(string $id): void
    {
        if (!can_edit('label_templates')) {
            $_SESSION['_flash']['error'] = 'You do not have permission to manage label templates.';
            redirect('/label-templates');
        }

        $template = LabelTemplate::findById((int) $id);
        if (!$template) {
            $_SESSION['_flash']['error'] = 'Template not found.';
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
