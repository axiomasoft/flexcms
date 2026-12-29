<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints\Compiler;

use FlexCMS\Content\Blueprints\Exceptions\SchemaCompileException;
use FlexCMS\Content\Blueprints\Field;

/**
 * Token-based PHP source transformer and standard unified diff generator for FormProposals.
 */
final class ProposalDiffBuilder
{
    public function transformPhpSource(
        string $source,
        FormProposal $proposal,
        int $nextVersion,
        ?Field $addedField,
        ?string $newLabel,
        ?string $newExposeAs,
    ): string {
        $tokens = $this->tokenizeWithOffsets($source);

        if ($proposal->operation === 'add_field' && $addedField instanceof Field) {
            $edits = $this->planDescribeVersionEdits($tokens, $nextVersion);
            $fieldsRange = $this->findFieldsArrayBounds($tokens);
            $insertAt = $this->lineStartOffset($source, $fieldsRange['closeOffset']);
            $edits[] = [
                'start' => $insertAt,
                'end' => $insertAt,
                'replacement' => $this->renderFieldExpression($addedField, '            ').",\n",
            ];

            return $this->applyByteEdits($source, $edits);
        }

        $itemSpan = $this->findFieldItemTokens($tokens, $proposal->fieldId);
        if ($itemSpan === null) {
            throw new SchemaCompileException(
                'source_field_not_found',
                "Unable to locate field '{$proposal->fieldId}' in base PHP source via tokenizer.",
                ['fieldId' => $proposal->fieldId, 'operation' => $proposal->operation],
            );
        }

        if ($proposal->operation === 'rename_label' && $newLabel !== null) {
            $labelCall = $this->findChainedMethodCall($tokens, $itemSpan['startIdx'], $itemSpan['endIdx'], 'label');
            if ($labelCall === null) {
                throw new SchemaCompileException(
                    'source_method_not_found',
                    "Unable to locate ->label(...) on field '{$proposal->fieldId}' in base PHP source.",
                    ['fieldId' => $proposal->fieldId],
                );
            }

            return $this->applyByteEdits($source, [[
                'start' => $labelCall['argsStartOffset'],
                'end' => $labelCall['argsEndOffset'],
                'replacement' => var_export($newLabel, true),
            ]]);
        }

        if ($proposal->operation === 'expose_field' && $newExposeAs !== null) {
            $exposeCall = $this->findChainedMethodCall($tokens, $itemSpan['startIdx'], $itemSpan['endIdx'], 'exposeAs');
            if ($exposeCall !== null) {
                return $this->applyByteEdits($source, [[
                    'start' => $exposeCall['argsStartOffset'],
                    'end' => $exposeCall['argsEndOffset'],
                    'replacement' => var_export($newExposeAs, true),
                ]]);
            }
            $hiddenCall = $this->findChainedMethodCall($tokens, $itemSpan['startIdx'], $itemSpan['endIdx'], 'hidden');
            if ($hiddenCall !== null) {
                return $this->applyByteEdits($source, [[
                    'start' => $hiddenCall['nameStartOffset'],
                    'end' => $hiddenCall['closeParenEndOffset'],
                    'replacement' => 'exposeAs('.var_export($newExposeAs, true).')',
                ]]);
            }
            $sinceCall = $this->findChainedMethodCall($tokens, $itemSpan['startIdx'], $itemSpan['endIdx'], 'sinceVersion');
            if ($sinceCall === null) {
                throw new SchemaCompileException('source_method_not_found', "Unable to locate ->sinceVersion(...) on '{$proposal->fieldId}'.");
            }
            $insertAt = $this->lineStartOffset($source, $sinceCall['arrowStartOffset']);

            return $this->applyByteEdits($source, [[
                'start' => $insertAt,
                'end' => $insertAt,
                'replacement' => '                ->exposeAs('.var_export($newExposeAs, true).")\n",
            ]]);
        }

        if ($proposal->operation === 'hide_field') {
            $exposeCall = $this->findChainedMethodCall($tokens, $itemSpan['startIdx'], $itemSpan['endIdx'], 'exposeAs');
            if ($exposeCall !== null) {
                return $this->applyByteEdits($source, [[
                    'start' => $exposeCall['nameStartOffset'],
                    'end' => $exposeCall['closeParenEndOffset'],
                    'replacement' => 'hidden()',
                ]]);
            }
            $hiddenCall = $this->findChainedMethodCall($tokens, $itemSpan['startIdx'], $itemSpan['endIdx'], 'hidden');
            if ($hiddenCall !== null) {
                return $source;
            }
            $sinceCall = $this->findChainedMethodCall($tokens, $itemSpan['startIdx'], $itemSpan['endIdx'], 'sinceVersion');
            if ($sinceCall === null) {
                throw new SchemaCompileException('source_method_not_found', "Unable to locate ->sinceVersion(...) on '{$proposal->fieldId}'.");
            }
            $insertAt = $this->lineStartOffset($source, $sinceCall['arrowStartOffset']);

            return $this->applyByteEdits($source, [[
                'start' => $insertAt,
                'end' => $insertAt,
                'replacement' => "                ->hidden()\n",
            ]]);
        }

        return $source;
    }

    /**
     * Generates a valid standard unified diff (compatible with `git apply --check`) with 3 lines of context.
     */
    public static function buildUnifiedDiff(string $relativePath, string $before, string $after, int $context = 3): string
    {
        $oldLines = self::splitLines($before);
        $newLines = self::splitLines($after);

        if ($oldLines === $newLines) {
            return '';
        }

        $ops = self::diffLinesLcs($oldLines, $newLines);
        $total = count($ops);

        $changedIndices = [];
        for ($i = 0; $i < $total; $i++) {
            if ($ops[$i]['type'] !== ' ') {
                $changedIndices[] = $i;
            }
        }
        if ($changedIndices === []) {
            return '';
        }

        $windows = [];
        foreach ($changedIndices as $idx) {
            $start = max(0, $idx - $context);
            $end = min($total - 1, $idx + $context);
            if ($windows !== [] && $start <= $windows[count($windows) - 1]['end'] + 1) {
                $windows[count($windows) - 1]['end'] = max($windows[count($windows) - 1]['end'], $end);
            } else {
                $windows[] = ['start' => $start, 'end' => $end];
            }
        }

        $out = [
            "--- a/{$relativePath}",
            "+++ b/{$relativePath}",
        ];

        foreach ($windows as $win) {
            $oldStart = null;
            $newStart = null;
            $oldCount = 0;
            $newCount = 0;
            $body = [];

            for ($i = $win['start']; $i <= $win['end']; $i++) {
                $op = $ops[$i];
                if ($oldStart === null) {
                    $oldStart = $op['oldLine'];
                }
                if ($newStart === null) {
                    $newStart = $op['newLine'];
                }
                if ($op['type'] === ' ') {
                    $oldCount++;
                    $newCount++;
                    $body[] = ' '.$op['text'];
                } elseif ($op['type'] === '-') {
                    $oldCount++;
                    $body[] = '-'.$op['text'];
                } else {
                    $newCount++;
                    $body[] = '+'.$op['text'];
                }
            }

            $out[] = sprintf('@@ -%d,%d +%d,%d @@', $oldStart ?? 1, $oldCount, $newStart ?? 1, $newCount);
            foreach ($body as $line) {
                $out[] = $line;
            }
        }

        return implode("\n", $out)."\n";
    }

    private function renderFieldExpression(Field $field, string $indent): string
    {
        $lines = [];
        if ($field->kind === 'integer') {
            $args = [
                'id: '.var_export($field->id, true),
                'column: '.var_export((string) $field->column, true),
            ];
            if ($field->rangeMin !== null) {
                $args[] = 'min: '.$field->rangeMin;
            }
            if ($field->rangeMax !== null) {
                $args[] = 'max: '.$field->rangeMax;
            }
            if ($field->unit !== null) {
                $args[] = 'unit: '.var_export($field->unit, true);
            }
            $lines[] = $indent.'Field::integer('.implode(', ', $args).')';
        } else {
            $args = [
                'id: '.var_export($field->id, true),
                'column: '.var_export((string) $field->column, true),
            ];
            if ($field->max !== null) {
                $args[] = 'max: '.$field->max;
            }
            $lines[] = $indent.'Field::text('.implode(', ', $args).')';
        }

        $chainIndent = $indent.'    ';
        $lines[] = $chainIndent.'->label('.var_export($field->label, true).')';
        if ($field->requiredOnCreate) {
            $lines[] = $chainIndent.'->requiredOnCreate()';
        }
        if ($field->nullableDuringTransition) {
            $lines[] = $chainIndent.'->nullableDuringTransition()';
        } elseif (! $field->nullable) {
            $lines[] = $chainIndent.'->notNull()';
        } else {
            $lines[] = $chainIndent.'->nullable()';
        }
        if ($field->exposeAs !== null) {
            $lines[] = $chainIndent.'->exposeAs('.var_export($field->exposeAs, true).')';
        } else {
            $lines[] = $chainIndent.'->hidden()';
        }
        if ($field->checkName !== null && $field->checkExpression !== null) {
            $lines[] = $chainIndent.'->check('.var_export($field->checkName, true).', '.var_export($field->checkExpression, true).')';
        }
        $lines[] = $chainIndent."->sinceVersion({$field->sinceVersion})";

        return implode("\n", $lines);
    }

    /**
     * @return list<array{id: int|null, text: string, offset: int}>
     */
    private function tokenizeWithOffsets(string $source): array
    {
        $raw = token_get_all($source);
        $out = [];
        $offset = 0;
        foreach ($raw as $tok) {
            if (is_array($tok)) {
                $out[] = ['id' => $tok[0], 'text' => $tok[1], 'offset' => $offset];
                $offset += strlen($tok[1]);
            } else {
                $out[] = ['id' => null, 'text' => $tok, 'offset' => $offset];
                $offset += strlen($tok);
            }
        }

        return $out;
    }

    /**
     * @param  list<array{id: int|null, text: string, offset: int}>  $tokens
     * @return list<array{start: int, end: int, replacement: string}>
     */
    private function planDescribeVersionEdits(array $tokens, int $nextVersion): array
    {
        $edits = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            if ($tokens[$i]['id'] !== T_FUNCTION) {
                continue;
            }
            $nameIdx = $this->nextSignificant($tokens, $i + 1);
            if ($nameIdx === null || $tokens[$nameIdx]['text'] !== 'describe') {
                continue;
            }

            $j = $nameIdx + 1;
            while ($j < $count && $tokens[$j]['text'] !== '{') {
                if ($tokens[$j]['id'] === T_VARIABLE && $tokens[$j]['text'] === '$version') {
                    $eq = $this->nextSignificant($tokens, $j + 1);
                    if ($eq !== null && $eq < $count && $tokens[$eq]['text'] === '=') {
                        $val = $this->nextSignificant($tokens, $eq + 1);
                        if ($val !== null && $tokens[$val]['id'] === T_LNUMBER) {
                            $edits[] = [
                                'start' => $tokens[$val]['offset'],
                                'end' => $tokens[$val]['offset'] + strlen($tokens[$val]['text']),
                                'replacement' => (string) $nextVersion,
                            ];
                        }
                    }
                }
                $j++;
            }

            while ($j < $count) {
                if ($tokens[$j]['id'] === T_STRING && $tokens[$j]['text'] === 'in_array') {
                    $openParen = $this->nextSignificant($tokens, $j + 1);
                    $varIdx = $openParen !== null ? $this->nextSignificant($tokens, $openParen + 1) : null;
                    if ($varIdx !== null && $tokens[$varIdx]['text'] === '$version') {
                        $k = $varIdx + 1;
                        while ($k < $count && $tokens[$k]['text'] !== '[') {
                            $k++;
                        }
                        if ($k < $count) {
                            $openBr = $k;
                            $closeBr = $openBr + 1;
                            $versions = [];
                            while ($closeBr < $count && $tokens[$closeBr]['text'] !== ']') {
                                if ($tokens[$closeBr]['id'] === T_LNUMBER) {
                                    $versions[] = (int) $tokens[$closeBr]['text'];
                                }
                                $closeBr++;
                            }
                            if ($closeBr < $count && ! in_array($nextVersion, $versions, true)) {
                                $versions[] = $nextVersion;
                                sort($versions, SORT_NUMERIC);
                                $edits[] = [
                                    'start' => $tokens[$openBr]['offset'],
                                    'end' => $tokens[$closeBr]['offset'] + 1,
                                    'replacement' => '['.implode(', ', $versions).']',
                                ];
                            }
                        }
                    }
                    break;
                }
                $j++;
            }

            break;
        }

        return $edits;
    }

    /**
     * @param  list<array{id: int|null, text: string, offset: int}>  $tokens
     * @return array{openIdx: int, closeIdx: int, openOffset: int, closeOffset: int}
     */
    private function findFieldsArrayBounds(array $tokens): array
    {
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if ($tokens[$i]['id'] !== T_VARIABLE || $tokens[$i]['text'] !== '$fields') {
                continue;
            }
            $eq = $this->nextSignificant($tokens, $i + 1);
            if ($eq === null || $tokens[$eq]['text'] !== '=') {
                continue;
            }
            $open = $this->nextSignificant($tokens, $eq + 1);
            if ($open === null || $tokens[$open]['text'] !== '[') {
                continue;
            }
            $depth = 0;
            for ($j = $open; $j < $count; $j++) {
                if ($tokens[$j]['text'] === '[') {
                    $depth++;
                } elseif ($tokens[$j]['text'] === ']') {
                    $depth--;
                    if ($depth === 0) {
                        return [
                            'openIdx' => $open,
                            'closeIdx' => $j,
                            'openOffset' => $tokens[$open]['offset'],
                            'closeOffset' => $tokens[$j]['offset'],
                        ];
                    }
                }
            }
        }

        throw new SchemaCompileException('source_fields_array_not_found', 'Unable to locate $fields = [...] array in base PHP source.');
    }

    /**
     * @param  list<array{id: int|null, text: string, offset: int}>  $tokens
     * @return ?array{startIdx: int, endIdx: int}
     */
    private function findFieldItemTokens(array $tokens, string $fieldId): ?array
    {
        $bounds = $this->findFieldsArrayBounds($tokens);
        $items = [];
        $itemStart = $bounds['openIdx'] + 1;
        $depth = 0;

        for ($i = $bounds['openIdx'] + 1; $i < $bounds['closeIdx']; $i++) {
            $t = $tokens[$i]['text'];
            if (in_array($t, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($t, [')', ']', '}'], true)) {
                $depth--;
            } elseif ($t === ',' && $depth === 0) {
                $items[] = ['startIdx' => $itemStart, 'endIdx' => $i - 1];
                $itemStart = $i + 1;
            }
        }
        if ($itemStart < $bounds['closeIdx']) {
            $items[] = ['startIdx' => $itemStart, 'endIdx' => $bounds['closeIdx'] - 1];
        }

        foreach ($items as $span) {
            for ($i = $span['startIdx']; $i <= $span['endIdx']; $i++) {
                if ($tokens[$i]['id'] === T_STRING && $tokens[$i]['text'] === 'id') {
                    $colon = $this->nextSignificant($tokens, $i + 1);
                    if ($colon !== null && $colon <= $span['endIdx'] && $tokens[$colon]['text'] === ':') {
                        $val = $this->nextSignificant($tokens, $colon + 1);
                        if ($val !== null && $val <= $span['endIdx'] && $tokens[$val]['id'] === T_CONSTANT_ENCAPSED_STRING) {
                            if ($this->decodePhpStringLiteral($tokens[$val]['text']) === $fieldId) {
                                return $span;
                            }
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  list<array{id: int|null, text: string, offset: int}>  $tokens
     * @return ?array{arrowStartOffset: int, nameStartOffset: int, argsStartOffset: int, argsEndOffset: int, closeParenEndOffset: int}
     */
    private function findChainedMethodCall(array $tokens, int $startIdx, int $endIdx, string $methodName): ?array
    {
        for ($i = $startIdx; $i <= $endIdx; $i++) {
            if ($tokens[$i]['id'] !== T_OBJECT_OPERATOR) {
                continue;
            }
            $nameIdx = $this->nextSignificant($tokens, $i + 1);
            if ($nameIdx === null || $nameIdx > $endIdx || $tokens[$nameIdx]['id'] !== T_STRING || $tokens[$nameIdx]['text'] !== $methodName) {
                continue;
            }
            $openParen = $this->nextSignificant($tokens, $nameIdx + 1);
            if ($openParen === null || $openParen > $endIdx || $tokens[$openParen]['text'] !== '(') {
                continue;
            }
            $depth = 0;
            for ($j = $openParen; $j <= $endIdx; $j++) {
                if ($tokens[$j]['text'] === '(') {
                    $depth++;
                } elseif ($tokens[$j]['text'] === ')') {
                    $depth--;
                    if ($depth === 0) {
                        return [
                            'arrowStartOffset' => $tokens[$i]['offset'],
                            'nameStartOffset' => $tokens[$nameIdx]['offset'],
                            'argsStartOffset' => $tokens[$openParen]['offset'] + 1,
                            'argsEndOffset' => $tokens[$j]['offset'],
                            'closeParenEndOffset' => $tokens[$j]['offset'] + 1,
                        ];
                    }
                }
            }
        }

        return null;
    }

    /** @param list<array{id: int|null, text: string, offset: int}> $tokens */
    private function nextSignificant(array $tokens, int $from): ?int
    {
        $count = count($tokens);
        for ($i = $from; $i < $count; $i++) {
            if (in_array($tokens[$i]['id'], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }

    private function decodePhpStringLiteral(string $literal): string
    {
        if (strlen($literal) < 2) {
            return $literal;
        }
        $quote = $literal[0];
        $inner = substr($literal, 1, -1);
        if ($quote === "'") {
            return str_replace(["\\'", '\\\\'], ["'", '\\'], $inner);
        }

        return stripcslashes($inner);
    }

    private function lineStartOffset(string $source, int $offset): int
    {
        $pos = strrpos(substr($source, 0, $offset), "\n");

        return $pos === false ? 0 : $pos + 1;
    }

    /**
     * @param  list<array{start: int, end: int, replacement: string}>  $edits
     */
    private function applyByteEdits(string $source, array $edits): string
    {
        usort($edits, static fn (array $a, array $b): int => $b['start'] <=> $a['start']);
        foreach ($edits as $edit) {
            $source = substr($source, 0, $edit['start']).$edit['replacement'].substr($source, $edit['end']);
        }

        return $source;
    }

    /** @return list<string> */
    private static function splitLines(string $text): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        if (str_ends_with($normalized, "\n")) {
            $normalized = substr($normalized, 0, -1);
        }

        return $normalized === '' ? [] : explode("\n", $normalized);
    }

    /**
     * @param  list<string>  $old
     * @param  list<string>  $new
     * @return list<array{type: string, text: string, oldLine: int, newLine: int}>
     */
    private static function diffLinesLcs(array $old, array $new): array
    {
        $n = count($old);
        $m = count($new);
        $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));

        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                if ($old[$i] === $new[$j]) {
                    $dp[$i][$j] = $dp[$i + 1][$j + 1] + 1;
                } else {
                    $dp[$i][$j] = $dp[$i + 1][$j] >= $dp[$i][$j + 1] ? $dp[$i + 1][$j] : $dp[$i][$j + 1];
                }
            }
        }

        $ops = [];
        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($old[$i] === $new[$j]) {
                $ops[] = ['type' => ' ', 'text' => $old[$i], 'oldLine' => $i + 1, 'newLine' => $j + 1];
                $i++;
                $j++;
            } elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) {
                $ops[] = ['type' => '-', 'text' => $old[$i], 'oldLine' => $i + 1, 'newLine' => $j + 1];
                $i++;
            } else {
                $ops[] = ['type' => '+', 'text' => $new[$j], 'oldLine' => $i + 1, 'newLine' => $j + 1];
                $j++;
            }
        }
        while ($i < $n) {
            $ops[] = ['type' => '-', 'text' => $old[$i], 'oldLine' => $i + 1, 'newLine' => $j + 1];
            $i++;
        }
        while ($j < $m) {
            $ops[] = ['type' => '+', 'text' => $new[$j], 'oldLine' => $i + 1, 'newLine' => $j + 1];
            $j++;
        }

        return $ops;
    }
}
