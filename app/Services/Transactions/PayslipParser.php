<?php

namespace App\Services\Transactions;

use App\Models\Transactions\Payslip;
use Illuminate\Support\Carbon;

/**
 * Lê o texto do demonstrativo de pagamento da folha (Apdata).
 *
 * Preferência: pdftotext -layout (colunas por posição no cabeçalho).
 * Fallback: texto sem layout (ex.: smalot/pdfparser), usando heurística
 * de descrição para separar vencimentos e descontos.
 */
class PayslipParser
{
    private const MONEY = '\d{1,3}(?:\.\d{3})*,\d{2}';

    /**
     * @return array{
     *     kind: string,
     *     reference_month: ?string,
     *     credit_date: ?string,
     *     base_salary: ?int,
     *     gross_amount: int,
     *     deductions_amount: int,
     *     net_amount: int,
     *     items: list<array{code: ?string, description: string, quantity: ?string, earnings: int, deductions: int, sort_order: int}>
     * }|null
     */
    public function parseText(string $text): ?array
    {
        $lines = preg_split('/\R/u', $text) ?: [];
        $columns = null;
        $layout = false;
        $items = [];
        $gross = null;
        $deductions = null;
        $net = null;

        foreach ($lines as $index => $line) {
            if ($columns === null) {
                $columns = $this->detectColumns($line);

                if ($columns !== null) {
                    $layout = $this->hasUsableLayout($columns);
                }

                continue;
            }

            if (preg_match('/^\s*TOTAIS\b/u', $line)) {
                $values = $this->moneyTokens($line);

                if (count($values) < 2) {
                    $values = $this->findTotalsAfter($lines, $index + 1);
                }

                $gross = isset($values[0]) ? $this->toCents($values[0]['value']) : null;
                $deductions = isset($values[1]) ? $this->toCents($values[1]['value']) : ($values === [] ? null : 0);

                continue;
            }

            if (($foundNet = $this->extractNet($line, $lines, $index)) !== null) {
                $net = $foundNet;

                break;
            }

            if ($gross === null && ($item = $this->parseItem($line, $columns, $layout, count($items))) !== null) {
                $items[] = $item;
            }
        }

        if ($items === [] || $net === null) {
            return null;
        }

        $gross ??= array_sum(array_column($items, 'earnings'));
        $deductions ??= array_sum(array_column($items, 'deductions'));

        return [
            'kind' => $this->detectKind($items),
            'reference_month' => $this->referenceMonth($text),
            'credit_date' => $this->creditDate($text),
            'base_salary' => $this->baseSalary($lines),
            'gross_amount' => $gross,
            'deductions_amount' => $deductions,
            'net_amount' => $net,
            'items' => $items,
        ];
    }

    /**
     * @return array{quantity: int, earnings: int, deductions: int}|null
     */
    private function detectColumns(string $line): ?array
    {
        if (!preg_match('/Cod\./u', $line) || !str_contains($line, 'Vencimentos') || !str_contains($line, 'Descontos')) {
            return null;
        }

        return [
            'quantity' => $this->columnEnd($line, 'Qtde.'),
            'earnings' => $this->columnEnd($line, 'Vencimentos'),
            'deductions' => $this->columnEnd($line, 'Descontos'),
        ];
    }

    /**
     * @param  array{quantity: int, earnings: int, deductions: int}  $columns
     */
    private function hasUsableLayout(array $columns): bool
    {
        if (min(array_values($columns)) < 0) {
            return false;
        }

        // Layout real: "Qtde.    Vencimentos"; smalot cola "Qtde.Vencimentos".
        return ($columns['earnings'] - $columns['quantity']) >= 15;
    }

    private function columnEnd(string $line, string $label): int
    {
        $position = mb_strpos($line, $label);

        return $position === false ? -1000 : $position + mb_strlen($label);
    }

    /**
     * @param  array{quantity: int, earnings: int, deductions: int}  $columns
     * @return array{code: ?string, description: string, quantity: ?string, earnings: int, deductions: int, sort_order: int}|null
     */
    private function parseItem(string $line, array $columns, bool $layout, int $sortOrder): ?array
    {
        return $layout
            ? $this->parseItemWithLayout($line, $columns, $sortOrder)
            : $this->parseItemWithoutLayout($line, $sortOrder);
    }

    /**
     * @param  array{quantity: int, earnings: int, deductions: int}  $columns
     * @return array{code: ?string, description: string, quantity: ?string, earnings: int, deductions: int, sort_order: int}|null
     */
    private function parseItemWithLayout(string $line, array $columns, int $sortOrder): ?array
    {
        if (!preg_match('/^\s*(\d{3,5})\s+(\S.*)$/u', $line, $match)) {
            return null;
        }

        $tokens = $this->moneyTokens($line);

        if ($tokens === []) {
            return null;
        }

        $description = trim(mb_substr($line, 0, $tokens[0]['start']));
        $description = trim((string) preg_replace('/^\s*'.preg_quote($match[1], '/').'\s+/u', '', $description));

        if ($description === '') {
            return null;
        }

        $item = [
            'code' => $match[1],
            'description' => $description,
            'quantity' => null,
            'earnings' => 0,
            'deductions' => 0,
            'sort_order' => $sortOrder,
        ];

        foreach ($tokens as $token) {
            $column = $this->nearestColumn($token['end'], $columns);

            if ($column === 'quantity') {
                $item['quantity'] = $token['value'];
            } else {
                $item[$column] += $this->toCents($token['value']);
            }
        }

        if ($item['earnings'] === 0 && $item['deductions'] === 0) {
            return null;
        }

        return $item;
    }

    /**
     * Texto sem colunas (smalot): "0004\t30,00 8.241,13Salário" ou "2103\t988,07INSS Normal".
     *
     * @return array{code: ?string, description: string, quantity: ?string, earnings: int, deductions: int, sort_order: int}|null
     */
    private function parseItemWithoutLayout(string $line, int $sortOrder): ?array
    {
        if (!preg_match('/^\s*(\d{3,5})\s+(\S.*)$/u', $line, $match)) {
            return null;
        }

        $code = $match[1];
        $rest = $match[2];
        $tokens = $this->moneyTokens($rest);

        if ($tokens === []) {
            return null;
        }

        $description = trim((string) preg_replace('/'.self::MONEY.'/u', ' ', $rest));
        $description = trim((string) preg_replace('/\s+/u', ' ', $description));

        if ($description === '') {
            return null;
        }

        $quantity = null;
        $amountToken = $tokens[0]['value'];

        if (count($tokens) >= 2) {
            $quantity = $tokens[0]['value'];
            $amountToken = $tokens[1]['value'];
        }

        $amount = $this->toCents($amountToken);
        $isDeduction = $this->looksLikeDeduction($description);

        return [
            'code' => $code,
            'description' => $description,
            'quantity' => $isDeduction && count($tokens) === 1 ? null : $quantity,
            'earnings' => $isDeduction ? 0 : $amount,
            'deductions' => $isDeduction ? $amount : 0,
            'sort_order' => $sortOrder,
        ];
    }

    private function looksLikeDeduction(string $description): bool
    {
        $normalized = mb_strtolower($description);

        return (bool) preg_match(
            '/\b(desc\.?|desconto|inss|irrf|imposto de renda|vale[-\s]?alimenta|vale[-\s]?transporte|pens[aã]o|adiantamento|fgts|contribu|sindical|emprest|empr[eé]stimo|plano de sa[uú]de|assist[eê]ncia|vgbl|pgbl|pp\.?\s*b[aá]sica)\b/u',
            $normalized,
        );
    }

    /**
     * @param  list<string>  $lines
     */
    private function extractNet(string $line, array $lines, int $index): ?int
    {
        if (preg_match('/L[ÍI]QUIDO:\s*('.self::MONEY.')/u', $line, $match)) {
            return $this->toCents($match[1]);
        }

        if (!preg_match('/L[ÍI]QUIDO:\s*$/u', $line) && !preg_match('/^\s*L[ÍI]QUIDO:\s*$/u', $line)) {
            return null;
        }

        for ($offset = 1; $offset <= 8; $offset++) {
            $candidate = $lines[$index + $offset] ?? null;

            if ($candidate === null) {
                break;
            }

            $tokens = $this->moneyTokens($candidate);

            if ($tokens !== []) {
                return $this->toCents($tokens[0]['value']);
            }
        }

        return null;
    }

    /**
     * Sem layout, "TOTAIS" vem sozinho e os dois valores aparecem depois
     * (às vezes depois do líquido). Procura a primeira linha com 2 monetários.
     *
     * @param  list<string>  $lines
     * @return list<array{value: string, start: int, end: int}>
     */
    private function findTotalsAfter(array $lines, int $start): array
    {
        for ($index = $start; $index < min($start + 24, count($lines)); $index++) {
            $tokens = $this->moneyTokens($lines[$index]);

            if (count($tokens) >= 2) {
                return $tokens;
            }
        }

        return [];
    }

    /**
     * @param  array{quantity: int, earnings: int, deductions: int}  $columns
     */
    private function nearestColumn(int $end, array $columns): string
    {
        $best = 'earnings';
        $bestDistance = PHP_INT_MAX;

        foreach ($columns as $name => $columnEnd) {
            $distance = abs($end - $columnEnd);

            if ($distance < $bestDistance) {
                $best = $name;
                $bestDistance = $distance;
            }
        }

        return $best;
    }

    /**
     * @return list<array{value: string, start: int, end: int}>
     */
    private function moneyTokens(string $line): array
    {
        preg_match_all('/(?<![\d.,])'.self::MONEY.'(?![\d,])/u', $line, $matches, PREG_OFFSET_CAPTURE);

        return array_map(function (array $match) use ($line): array {
            $start = mb_strlen(substr($line, 0, $match[1]));

            return [
                'value' => $match[0],
                'start' => $start,
                'end' => $start + mb_strlen($match[0]),
            ];
        }, $matches[0]);
    }

    /**
     * @param  list<array{description: string, earnings: int}>  $items
     */
    private function detectKind(array $items): string
    {
        foreach ($items as $item) {
            if ($item['earnings'] > 0 && str($item['description'])->lower()->contains('adiantamento')) {
                return Payslip::KIND_ADVANCE;
            }
        }

        return Payslip::KIND_MONTHLY;
    }

    private function referenceMonth(string $text): ?string
    {
        if (preg_match('/M[êe]s\s*\/\s*Ano.*\R.*?\b(\d{2})\/(\d{4})\b/u', $text, $match)) {
            return $match[2].'-'.$match[1];
        }

        // Fallback sem layout: valor nas linhas seguintes ao rótulo.
        if (preg_match('/M[êe]s\s*\/\s*Ano\b(.*)$/us', $text, $after)
            && preg_match('/\b(\d{2})\/(\d{4})\b/u', $after[1], $match)) {
            return $match[2].'-'.$match[1];
        }

        return null;
    }

    private function creditDate(string $text): ?string
    {
        if (preg_match('/Data de Cr[ée]dito.*\R.*?\b(\d{2}\/\d{2}\/\d{4})\b/u', $text, $match)) {
            return Carbon::createFromFormat('d/m/Y', $match[1])->toDateString();
        }

        if (preg_match('/Data de Cr[ée]dito\b(.*)$/us', $text, $after)
            && preg_match('/\b(\d{2}\/\d{2}\/\d{4})\b/u', $after[1], $match)) {
            return Carbon::createFromFormat('d/m/Y', $match[1])->toDateString();
        }

        return null;
    }

    /**
     * @param  list<string>  $lines
     */
    private function baseSalary(array $lines): ?int
    {
        foreach ($lines as $index => $line) {
            if (str_contains($line, 'Matrícula') && str_contains($line, 'Salário')) {
                $tokens = $this->moneyTokens($lines[$index + 1] ?? '');

                return isset($tokens[0]) ? $this->toCents($tokens[0]['value']) : null;
            }

            // Fallback: salário aparece colado ("8.241,1300 00") depois de Matrícula.
            if (str_contains($line, 'Matrícula') || str_contains($line, 'Salário')) {
                for ($offset = 1; $offset <= 6; $offset++) {
                    $candidate = $lines[$index + $offset] ?? '';
                    $tokens = $this->moneyTokens($candidate);

                    if ($tokens !== []) {
                        return $this->toCents($tokens[0]['value']);
                    }
                }
            }
        }

        return null;
    }

    private function toCents(string $value): int
    {
        return (int) round(((float) str_replace(['.', ','], ['', '.'], $value)) * 100);
    }
}
