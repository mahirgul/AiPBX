<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Automated UI Design Standard linter for all portal views.
 *
 * Enforces the AiPBX UI Standard (docs/UI_STANDARD.md):
 *  1. No legacy tooltip classes (.field-help, .form-label-help, .field-help-tip).
 *  2. No table drag-and-drop row reorder handles (row-drag-handle, enableRowReorder).
 *  3. Standard delete icon (fa-trash / fa-trash-alt) — never fa-phone-slash or fa-user-times;
 *     standard table edit icon (fa-edit) — never fa-pen / fa-pencil / fa-pencil-alt / fa-sliders-h.
 *  4. uiStatusToggleForm() lives INSIDE the Actions <td> (first button in .table-actions-cell), never in a separate Status <td>.
 *  5. No standalone ID / '#' display columns in tables (except explicit non-ID allowlist).
 *  6. Icon-only status indicators in tables (uiStatusToggleForm + no raw Active/Inactive text badges).
 */
final class UiConsistencyTest extends TestCase
{
    private const VIEWS_DIR = __DIR__ . '/../../templates/views';
    private const UI_HELPERS = __DIR__ . '/../../src/ui_helpers.php';
    private const UI_CSS_DIR = __DIR__ . '/../../assets/css/ui';

    /**
     * Extract every balanced [...] first-argument list passed to uiTableOpen([...])
     * without truncating at nested column arrays like ['label' => ..., 'class' => ...].
     *
     * @return list<array{body: string, end_pos: int}>
     */
    private static function extractUiTableOpenHeaders(string $src): array
    {
        $results = [];
        $offset = 0;
        while (preg_match('/uiTableOpen\s*\(\s*\[/i', $src, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $openBracketPos = (int) $m[0][1] + strlen($m[0][0]) - 1;
            $len = strlen($src);
            $depth = 0;
            $inSingle = false;
            $inDouble = false;
            $escape = false;
            $endPos = -1;
            for ($i = $openBracketPos; $i < $len; $i++) {
                $ch = $src[$i];
                if ($escape) {
                    $escape = false;
                    continue;
                }
                if ($inSingle) {
                    if ($ch === '\\') {
                        $escape = true;
                    } elseif ($ch === "'") {
                        $inSingle = false;
                    }
                    continue;
                }
                if ($inDouble) {
                    if ($ch === '\\') {
                        $escape = true;
                    } elseif ($ch === '"') {
                        $inDouble = false;
                    }
                    continue;
                }
                if ($ch === "'") {
                    $inSingle = true;
                } elseif ($ch === '"') {
                    $inDouble = true;
                } elseif ($ch === '[') {
                    $depth++;
                } elseif ($ch === ']') {
                    $depth--;
                    if ($depth === 0) {
                        $endPos = $i;
                        break;
                    }
                }
            }
            if ($endPos === -1) {
                break;
            }
            $results[] = [
                'body' => substr($src, $openBracketPos + 1, $endPos - $openBracketPos - 1),
                'end_pos' => $endPos,
            ];
            $offset = $endPos + 1;
        }
        return $results;
    }

    /** Count top-level array items inside a uiTableOpen([...]) body when static (no conditionals/spreads). */
    private static function countStaticColumns(string $body): ?int
    {
        $trimmed = trim($body);
        if ($trimmed === '' || str_contains($trimmed, '...') || preg_match('/\?.*:/s', $trimmed)) {
            return null;
        }
        $len = strlen($trimmed);
        $depth = 0;
        $inSingle = false;
        $inDouble = false;
        $escape = false;
        $count = 1;
        $hasContentAfterComma = false;
        for ($i = 0; $i < $len; $i++) {
            $ch = $trimmed[$i];
            if ($escape) {
                $escape = false;
                continue;
            }
            if ($inSingle) {
                if ($ch === '\\') $escape = true;
                elseif ($ch === "'") $inSingle = false;
                continue;
            }
            if ($inDouble) {
                if ($ch === '\\') $escape = true;
                elseif ($ch === '"') $inDouble = false;
                continue;
            }
            if ($ch === "'") {
                $inSingle = true;
                $hasContentAfterComma = true;
            } elseif ($ch === '"') {
                $inDouble = true;
                $hasContentAfterComma = true;
            } elseif ($ch === '[' || $ch === '(') {
                $depth++;
                $hasContentAfterComma = true;
            } elseif ($ch === ']' || $ch === ')') {
                $depth--;
            } elseif ($ch === ',' && $depth === 0) {
                $count++;
                $hasContentAfterComma = false;
            } elseif (!ctype_space($ch)) {
                $hasContentAfterComma = true;
            }
        }
        if (!$hasContentAfterComma) {
            $count--;
        }
        return $count > 0 ? $count : null;
    }

    /**
     * Views with genuine non-ID '#' columns:
     * - pause_reports/_reasons_tab.php: break code number
     * - my_phone/index.php: voicemail message slot number
     * - cdr_reports/index.php: call-journey expand toggle column
     */
    private const ALLOW_HASH_COLUMN = [
        'pause_reports/_reasons_tab.php',
        'my_phone/index.php',
        'cdr_reports/index.php',
    ];

    /** @return array<string, string> relative path => file contents */
    private static function allViewFiles(): array
    {
        $root = realpath(self::VIEWS_DIR);
        if ($root === false) {
            return [];
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        $files = [];
        foreach ($it as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $abs = $file->getPathname();
            $rel = ltrim(str_replace('\\', '/', substr($abs, strlen($root))), '/');
            $files[$rel] = (string) file_get_contents($abs);
        }
        ksort($files);
        return $files;
    }

    public function testNoLegacyTooltipClasses(): void
    {
        $violations = [];
        foreach (self::allViewFiles() as $rel => $src) {
            if (preg_match_all('/\b(?:field-help|form-label-help|field-help-tip)\b/', $src, $m)) {
                $violations[] = "{$rel}: legacy tooltip class(es): " . implode(', ', array_unique($m[0]));
            }
        }
        $this->assertSame([], $violations, "Legacy tooltip classes found:\n" . implode("\n", $violations));
    }

    public function testNoTableDragAndDropHandles(): void
    {
        $violations = [];
        foreach (self::allViewFiles() as $rel => $src) {
            if (preg_match_all('/\b(?:row-drag-handle|enableRowReorder)\b/', $src, $m)) {
                $violations[] = "{$rel}: drag-and-drop handle/call: " . implode(', ', array_unique($m[0]));
            }
        }
        $this->assertSame([], $violations, "Table drag-and-drop handles found:\n" . implode("\n", $violations));
    }

    public function testDeleteActionsUseStandardTrashIcon(): void
    {
        $violations = [];
        foreach (self::allViewFiles() as $rel => $src) {
            // Check uiRowActions(..., 'fa-phone-slash' | 'fa-user-times')
            if (preg_match_all('/uiRowActions\s*\([^;]*?(fa-phone-slash|fa-user-times)/', $src, $m)) {
                $violations[] = "{$rel}: uiRowActions() uses disallowed delete icon: " . implode(', ', array_unique($m[1]));
            }
            // Check <form> delete blocks using fa-phone-slash or fa-user-times
            if (preg_match_all('/<form\b[^>]*>.*?<\/form>/is', $src, $forms)) {
                foreach ($forms[0] as $form) {
                    if (preg_match('/\b(?:delete_|remove_|action"\s+value="delete)/i', $form)
                        && preg_match('/\b(fa-phone-slash|fa-user-times)\b/', $form, $im)) {
                        $violations[] = "{$rel}: delete <form> uses disallowed icon {$im[1]} (must use fa-trash / fa-trash-alt)";
                    }
                }
            }
            // Check <button> delete controls using fa-phone-slash or fa-user-times
            if (preg_match_all('/<button\b[^>]*>.*?<\/button>/is', $src, $btns)) {
                foreach ($btns[0] as $btn) {
                    if (preg_match('/\b(?:delete[A-Z_]|remove[A-Z_]|confirm_delete)/i', $btn)
                        && preg_match('/\b(fa-phone-slash|fa-user-times)\b/', $btn, $im)) {
                        $violations[] = "{$rel}: delete <button> uses disallowed icon {$im[1]} (must use fa-trash / fa-trash-alt)";
                    }
                }
            }
        }
        $this->assertSame([], $violations, "Non-standard delete icons found:\n" . implode("\n", $violations));
    }

    public function testEditActionsUseStandardEditIcon(): void
    {
        $violations = [];
        foreach (self::allViewFiles() as $rel => $src) {
            if (!preg_match_all('/<td\b[^>]*>(.*?)<\/td>/is', $src, $cells)) {
                continue;
            }
            foreach ($cells[1] as $body) {
                if (!preg_match_all('/<(?:button|a)\b[^>]*>.*?<\/(?:button|a)>/is', $body, $controls)) {
                    continue;
                }
                foreach ($controls[0] as $ctrl) {
                    $isEditControl = preg_match(
                        '/\b(?:openEdit[A-Za-z0-9_]*|edit[A-Z][A-Za-z0-9_]*\(|edit_[a-z0-9_]+|edit=[a-z0-9_]+)\b|t\(\s*\'(?:common\.edit|[a-z0-9_]+\.(?:btn_edit|edit|action_edit|edit_btn|edit_title))\'\s*\)/i',
                        $ctrl
                    ) === 1;
                    if (!$isEditControl) {
                        continue;
                    }
                    if (preg_match('/\b(fa-pen|fa-pencil|fa-pencil-alt|fa-sliders-h)\b/', $ctrl, $im)) {
                        $violations[] = "{$rel}: table edit action uses disallowed icon {$im[1]} (must use fa-edit)";
                    }
                }
            }
        }
        $this->assertSame([], $violations, "Non-standard edit icons found in tables:\n" . implode("\n", $violations));
    }

    public function testStatusToggleLivesInsideActionsCell(): void
    {
        $violations = [];
        foreach (self::allViewFiles() as $rel => $src) {
            if (!str_contains($src, 'uiStatusToggleForm(')) {
                continue;
            }
            if (preg_match_all('/<td\b([^>]*)>(.*?)<\/td>/is', $src, $cells, PREG_SET_ORDER)) {
                foreach ($cells as $cell) {
                    $attrs = $cell[1];
                    $body = $cell[2];
                    if (!str_contains($body, 'uiStatusToggleForm(')) {
                        continue;
                    }
                    $inActionsCell = str_contains($attrs, 'table-actions-cell')
                        || str_contains($body, 'table-actions-cell')
                        || preg_match('/uiRowActions\s*\(|\bfa-(?:edit|pen|trash|trash-alt|cog|sliders|play|sync|key)\b|\b(?:delete_|openEdit|editMapping|editModal)/i', $body) === 1;
                    if (!$inActionsCell) {
                        $violations[] = "{$rel}: uiStatusToggleForm() is in a standalone <td> (must be inside the Actions <td> / .table-actions-cell)";
                    }
                }
            }
        }
        $this->assertSame([], $violations, "Standalone Status toggle <td> found (must be inside Actions <td>):\n" . implode("\n", $violations));
    }

    public function testNoStandaloneIdColumnsInTables(): void
    {
        $violations = [];
        foreach (self::allViewFiles() as $rel => $src) {
            $allowHash = in_array($rel, self::ALLOW_HASH_COLUMN, true);

            // Raw <th>#</th> or <th>ID</th>
            if (preg_match_all('/<th\b[^>]*>\s*(#|ID)\s*<\/th>/i', $src, $m)) {
                foreach ($m[1] as $hdr) {
                    if ($hdr === '#' && $allowHash) {
                        continue;
                    }
                    $violations[] = "{$rel}: raw standalone <th>{$hdr}</th> column";
                }
            }

            // uiTableOpen([...]) header entries for '#' or 'ID' or common.id / *.col_id / *.th_id
            foreach (self::extractUiTableOpenHeaders($src) as $tbl) {
                $headerList = $tbl['body'];
                if (!$allowHash && preg_match("/(?:'label'\s*=>\s*)?'#'/", $headerList)) {
                    $violations[] = "{$rel}: uiTableOpen() defines standalone '#' column";
                }
                if (preg_match("/(?:'label'\s*=>\s*)?'ID'|t\(\s*'(?:common\.id|[a-z0-9_]+\.(?:col_id|th_id))'\s*\)/i", $headerList, $hm)) {
                    // cdr_reports.col_id is the call-journey expand toggle ('#'), not a DB ID column.
                    if ($rel === 'cdr_reports/index.php' && stripos($hm[0], 'cdr_reports.col_id') !== false) {
                        continue;
                    }
                    $violations[] = "{$rel}: uiTableOpen() defines standalone ID column ({$hm[0]})";
                }
            }
        }
        $this->assertSame([], $violations, "Standalone ID/# columns found:\n" . implode("\n", $violations));
    }

    public function testCssContainsNoLegacyTooltipOrDragRules(): void
    {
        $cssDir = realpath(self::UI_CSS_DIR);
        $this->assertNotFalse($cssDir);
        $violations = [];
        foreach (glob($cssDir . '/*.css') ?: [] as $file) {
            $src = (string) file_get_contents($file);
            if (preg_match_all('/\.(?:field-help|form-label-help|field-help-tip|row-drag-handle|row-dragging)\b/', $src, $m)) {
                $violations[] = basename($file) . ': prohibited legacy CSS selector(s): ' . implode(', ', array_unique($m[0]));
            }
        }
        $this->assertSame([], $violations, "Legacy tooltip/drag CSS found:\n" . implode("\n", $violations));
    }

    public function testTableEmptyRowColspanMatchesHeaderCount(): void
    {
        $violations = [];
        foreach (self::allViewFiles() as $rel => $src) {
            $tables = self::extractUiTableOpenHeaders($src);
            foreach ($tables as $idx => $tbl) {
                $colCount = self::countStaticColumns($tbl['body']);
                if ($colCount === null) {
                    continue;
                }
                $nextStart = $tables[$idx + 1]['end_pos'] ?? strlen($src);
                $slice = substr($src, $tbl['end_pos'], $nextStart - $tbl['end_pos']);
                $closePos = strpos($slice, 'uiTableClose()');
                if ($closePos !== false) {
                    $slice = substr($slice, 0, $closePos);
                }
                if (preg_match('/uiTableEmptyRow\s*\(\s*(\d+)\s*,/', $slice, $em)) {
                    $emptySpan = (int) $em[1];
                    if ($emptySpan !== $colCount) {
                        $violations[] = "{$rel}: uiTableEmptyRow({$emptySpan}) does not match uiTableOpen() column count ({$colCount})";
                    }
                }
            }
        }
        $this->assertSame([], $violations, "Table empty-row colspan mismatch:\n" . implode("\n", $violations));
    }

    public function testDeleteButtonsInTablesUseDangerStyle(): void
    {
        $violations = [];
        foreach (self::allViewFiles() as $rel => $src) {
            if (!preg_match_all('/<td\b[^>]*>(.*?)<\/td>/is', $src, $cells)) {
                continue;
            }
            foreach ($cells[1] as $body) {
                if (!preg_match_all('/<button\b[^>]*>.*?<\/button>/is', $body, $btns)) {
                    continue;
                }
                foreach ($btns[0] as $btn) {
                    if (!preg_match('/\bfa-trash(?:-alt)?\b/', $btn)) {
                        continue;
                    }
                    if (!preg_match('/\bbtn-danger\b/', $btn)) {
                        $violations[] = "{$rel}: table trash delete button missing btn-danger class";
                    }
                }
            }
        }
        $this->assertSame([], $violations, "Non-danger delete button(s) found in tables:\n" . implode("\n", $violations));
    }

    public function testStatusBadgesUseIconOnlyStyle(): void
    {
        $helperSrc = (string) file_get_contents(self::UI_HELPERS);
        $this->assertStringContainsString('ui-status-icon', $helperSrc, 'uiStatusToggleForm() must render .ui-status-icon');
        $this->assertStringContainsString('ui-status-toggle', $helperSrc, 'uiStatusToggleForm() editable button must use .ui-status-toggle');

        $violations = [];
        foreach (self::allViewFiles() as $rel => $src) {
            if (!preg_match_all('/<td\b[^>]*>(.*?)<\/td>/is', $src, $cells)) {
                continue;
            }
            foreach ($cells[1] as $body) {
                if (preg_match('/<span\s+class="[^"]*\bbadge\s+badge-(?:success|secondary|danger)\b[^"]*"[^>]*>[^<]*<\?php\s+echo\s+t\(\s*\'(?:common\.(?:active|inactive)|[a-z0-9_]+\.(?:status_active|status_inactive|active|inactive|badge_active|badge_inactive))\'\s*\)\s*;\s*\?>\s*<\/span>/i', $body, $bm)) {
                    $violations[] = "{$rel}: table <td> renders raw text Active/Inactive badge instead of .ui-status-icon ({$bm[0]})";
                }
                if (preg_match('/<button\b[^>]*class="[^"]*\bbadge(?:-btn)?\b[^"]*"[^>]*>.*?t\(\s*\'common\.(?:active|inactive|passive)\'/is', $body)) {
                    $violations[] = "{$rel}: table <td> renders raw text Active/Inactive badge button instead of uiStatusToggleForm()";
                }
            }
        }
        $this->assertSame([], $violations, "Raw text Active/Inactive badges found in table cells:\n" . implode("\n", $violations));
    }
}
