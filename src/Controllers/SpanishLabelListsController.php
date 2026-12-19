<?php

declare(strict_types=1);

namespace SDS\Controllers;

use SDS\Core\CSRF;
use SDS\Core\Database;
use SDS\Services\SpanishLabelLists;

/**
 * GHS Labels > Manage lists (/labels/es-lists; owner, 2026-12-18;
 * migration 076): the importers (IMPORTADOR) and product types (PRODUCTO)
 * the Mexico / South America label is printed from ("Drop down list with
 * the ability to add/remove options from that list"). Viewing needs read
 * access to GHS Labels; adding and removing needs full access to Label
 * Templates (admins have it) and the CSRF token; each change is audited
 * (SpanishLabelLists). Remove asks for confirmation on the page.
 */
class SpanishLabelListsController
{
    private const PAGE = '/labels/es-lists';

    private const NO_PERMISSION = 'You do not have permission to change the Mexico / South America label lists. Admins and users with full access to Label Templates can.';

    public function index(): void
    {
        if (!can_read('labels')) {
            $_SESSION['_flash']['error'] = 'You do not have permission to access GHS Labels.';
            redirect('/');
        }
        $db = Database::getInstance();
        view('labels/es-lists', [
            'pageTitle'    => 'Mexico / South America label lists',
            'available'    => SpanishLabelLists::available($db),
            'importers'    => SpanishLabelLists::importers($db),
            'productTypes' => SpanishLabelLists::productTypes($db),
            'canEdit'      => can_edit('label_templates'),
        ]);
    }

    /** POST /labels/es-lists/importers: add an importer (name, address lines). */
    public function addImporter(): void
    {
        $db = $this->guard();
        $r = SpanishLabelLists::addImporter($db, (string) ($_POST['name'] ?? ''), (string) ($_POST['address'] ?? ''), current_user_id());
        $_SESSION['_flash'][$r['ok'] ? 'success' : 'error'] = $r['message'];
        if ($r['ok'] && ($row = SpanishLabelLists::importer($db, $r['id'])) !== null) {
            $warnings = [];
            // The header keeps 6 pt unless the importer is very long; then the importer alone prints smaller (as the English labels' company block does).
            $size = SpanishLabelLists::headerSize($db, (string) $row['name'], (string) $row['address']);
            if ($size < 6.0) {
                $warnings[] = 'This importer\'s name and address are long: on the label they print at ' . self::points($size)
                    . ' pt instead of 6 pt or more (the other lines keep 6 pt). To keep 6 pt, remove it and add it again with shorter lines or fewer lines.';
            }
            // GHS asks for the supplier's telephone number too (review 2026-12-18).
            if (!SpanishLabelLists::hasPhone((string) $row['address'])) {
                $warnings[] = 'No telephone number was found in the address. GHS labels name the importer with its address and telephone number: '
                    . 'to add one, remove the importer and add it again with a line such as TEL. +52 55 1234 5678.';
            }
            if ($warnings !== []) {
                $_SESSION['_flash']['warning'] = implode(' ', $warnings);
            }
        }
        redirect(self::PAGE);
    }

    /** A size in pt as the warnings print it (5.75, 6). */
    private static function points(float $size): string
    {
        return rtrim(rtrim(number_format($size, 2, '.', ''), '0'), '.');
    }

    /** POST /labels/es-lists/importers/{id}/remove */
    public function removeImporter(string $id): void
    {
        $db = $this->guard();
        $row = SpanishLabelLists::removeImporter($db, (int) $id, current_user_id());
        if ($row === null) {
            $_SESSION['_flash']['error'] = 'That importer is not on the list (it may have been removed already).';
        } else {
            $_SESSION['_flash']['success'] = 'Removed importer ' . $row['name'] . '. Labels already printed are not affected.';
        }
        redirect(self::PAGE);
    }

    /** POST /labels/es-lists/product-types: add a product type. */
    public function addProductType(): void
    {
        $db = $this->guard();
        $r = SpanishLabelLists::addProductType($db, (string) ($_POST['name'] ?? ''), current_user_id());
        $_SESSION['_flash'][$r['ok'] ? 'success' : 'error'] = $r['message'];
        if ($r['ok'] && ($row = SpanishLabelLists::productType($db, $r['id'])) !== null) {
            // A long product type takes room from the importer: say which importers it makes print
            // below 6 pt (smaller than with a one-word product type; review 2026-12-18).
            $small = [];
            foreach (SpanishLabelLists::importers($db) as $imp) {
                $size = SpanishLabelLists::headerSize($db, (string) $imp['name'], (string) $imp['address'], (string) $row['name']);
                if ($size < 6.0 && $size < SpanishLabelLists::headerSize($db, (string) $imp['name'], (string) $imp['address'], 'TINTAS') - 1e-9) {
                    $small[] = $imp['name'] . ' (' . self::points($size) . ' pt)';
                }
            }
            if ($small !== []) {
                $_SESSION['_flash']['warning'] = 'This product type is long: with it, the name and address of ' . implode(', ', $small)
                    . ' print below 6 pt on the label (the other lines keep 6 pt). A shorter product type keeps 6 pt.';
            }
        }
        redirect(self::PAGE);
    }

    /** POST /labels/es-lists/product-types/{id}/remove */
    public function removeProductType(string $id): void
    {
        $db = $this->guard();
        $row = SpanishLabelLists::removeProductType($db, (int) $id, current_user_id());
        if ($row === null) {
            $_SESSION['_flash']['error'] = 'That product type is not on the list (it may have been removed already).';
        } else {
            $_SESSION['_flash']['success'] = 'Removed product type ' . $row['name'] . '. Labels already printed are not affected.';
        }
        redirect(self::PAGE);
    }

    /** Every change: full access to Label Templates, the CSRF token, migration 076. */
    private function guard(): Database
    {
        if (!can_edit('label_templates')) {
            $_SESSION['_flash']['error'] = self::NO_PERMISSION;
            redirect(self::PAGE);
        }
        CSRF::validateRequest();
        $db = Database::getInstance();
        if (!SpanishLabelLists::available($db)) {
            $_SESSION['_flash']['error'] = 'The Mexico / South America label lists need migration 076: run update.sh.';
            redirect(self::PAGE);
        }
        return $db;
    }
}
