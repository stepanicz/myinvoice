<?php

declare(strict_types=1);

namespace MyInvoice\Service\Export;

use MyInvoice\Infrastructure\Database\Connection;

/**
 * Vystavené faktury jednoho dodavatele za období pro účetní program (jen čtení).
 *
 * Vrací dvě věci vedle sebe:
 *   - `pohoda_xml`: platné doklady v Pohoda XML (tentýž exportér jako ruční export v administraci),
 *   - `doklady`:    seznam všech dokladů VČETNĚ stornovaných, které Pohoda XML vynechává.
 *
 * Koncepty (`draft`) a interní stornovací záznamy (`cancellation`, bez čísla) se nevydávají nikdy.
 */
final class AccountingExport
{
    public const VERSION = 1;

    public function __construct(
        private readonly Connection $db,
        private readonly PohodaXmlExporter $pohoda,
    ) {}

    /** ID dodavatele podle IČO; null = není, nebo je IČO víc než jednou (nejednoznačné). */
    public function supplierIdByIc(string $ic): ?int
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM supplier WHERE ic = ?');
        $stmt->execute([$ic]);
        $ids = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        return count($ids) === 1 ? (int) $ids[0] : null;
    }

    /**
     * @param ?string $from datum vystavení od (YYYY-MM-DD), null = bez meze
     * @param ?string $to   datum vystavení do (YYYY-MM-DD), null = bez meze
     */
    public function export(int $supplierId, string $ic, ?string $from, ?string $to): array
    {
        $sql = "SELECT i.id, i.varsymbol, i.invoice_type, i.status, i.issue_date, i.tax_date,
                       i.total_with_vat, i.advance_paid_amount, i.reverse_charge, i.cancelled_at,
                       cur.code AS currency, c.company_name
                  FROM invoices i
                  JOIN currencies cur ON cur.id = i.currency_id
                  JOIN clients c ON c.id = i.client_id
                 WHERE i.supplier_id = ?
                   AND i.invoice_type IN ('invoice','proforma','credit_note')
                   AND i.status IN ('issued','sent','reminded','paid','cancelled')";
        $params = [$supplierId];
        if ($from !== null) { $sql .= ' AND i.issue_date >= ?'; $params[] = $from; }
        if ($to !== null)   { $sql .= ' AND i.issue_date <= ?'; $params[] = $to; }
        $stmt = $this->db->pdo()->prepare($sql . ' ORDER BY i.issue_date, i.id');
        $stmt->execute($params);

        $doklady = [];
        $platne = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $doklady[] = self::row($r);
            if ($r['status'] !== 'cancelled') {
                $platne[] = (int) $r['id'];
            }
        }

        return [
            'verze'      => self::VERSION,
            'ico'        => $ic,
            'od'         => $from,
            'do'         => $to,
            'doklady'    => $doklady,
            // base64: XML je ve Windows-1250, do JSON (UTF-8) přímo nejde
            'pohoda_xml' => $platne === [] ? null
                : base64_encode($this->pohoda->export($platne, $supplierId, 'ucetnictvi')['content']),
        ];
    }

    /** Řádek seznamu; částky jsou řetězce, aby se haléře nerozjely přes float. */
    public static function row(array $r): array
    {
        return [
            'id'              => (int) $r['id'],
            'cislo'           => $r['varsymbol'] !== null ? (string) $r['varsymbol'] : null,
            'druh'            => match ($r['invoice_type']) {
                'proforma'    => 'zaloha',
                'credit_note' => 'dobropis',
                default       => 'faktura',
            },
            'stornovano'      => $r['status'] === 'cancelled',
            'datum_storna'    => $r['cancelled_at'] !== null ? substr((string) $r['cancelled_at'], 0, 10) : null,
            'datum_vystaveni' => (string) $r['issue_date'],
            'duzp'            => $r['tax_date'] !== null ? (string) $r['tax_date'] : null,
            'celkem'          => number_format((float) $r['total_with_vat'], 2, '.', ''),
            'mena'            => (string) $r['currency'],
            'odecteno_zaloh'  => number_format((float) $r['advance_paid_amount'], 2, '.', ''),
            'preneseni_dph'   => (int) $r['reverse_charge'] === 1,
            'odberatel'       => (string) $r['company_name'],
        ];
    }

    /** Přesně YYYY-MM-DD a existující den. */
    public static function isDate(string $value): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $d !== false && $d->format('Y-m-d') === $value;
    }
}
