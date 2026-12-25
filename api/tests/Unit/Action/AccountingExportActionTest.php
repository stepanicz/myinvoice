<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Action;

use MyInvoice\Action\Invoice\AccountingExportAction;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Export\AccountingExport;
use MyInvoice\Service\Export\PohodaXmlExporter;
use MyInvoice\Service\IpMatcher;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Brány přístupu účetního programu: všechny odmítnou dřív, než se sáhne na databázi. */
final class AccountingExportActionTest extends TestCase
{
    private const KEY = 'klic-jen-pro-test';

    private function call(array $cfg, string $key = self::KEY, string $query = ''): int
    {
        $config = new Config(['accounting_export' => $cfg]);   // bez db.*: dotaz do DB by spadl
        $db = new Connection($config);
        $action = new AccountingExportAction(
            $config,
            new AccountingExport($db, new PohodaXmlExporter(new InvoiceRepository($db), $db)),
            new ActivityLogger($db),
            new IpMatcher(),
        );
        $r = (new ServerRequestFactory())->createServerRequest('GET', 'https://x/api/public/ucetnictvi/faktury' . $query);
        if ($key !== '') $r = $r->withHeader(AccountingExportAction::HEADER, $key);
        return $action($r, (new ResponseFactory())->createResponse())->getStatusCode();
    }

    private function cfg(): array
    {
        return ['key_sha256' => hash('sha256', self::KEY), 'supplier_ic' => '12345678'];
    }

    public function testBezNastaveniVypnuto(): void
    {
        self::assertSame(404, $this->call([]));
        self::assertSame(404, $this->call(['key_sha256' => '', 'supplier_ic' => '12345678']));
        self::assertSame(404, $this->call(['key_sha256' => hash('sha256', self::KEY), 'supplier_ic' => '']));
        self::assertSame(404, $this->call(['key_sha256' => self::KEY, 'supplier_ic' => '12345678']), 'klíč místo otisku nezapne nic');
    }

    public function testSpatnyNeboChybejiciKlic(): void
    {
        self::assertSame(403, $this->call($this->cfg(), 'jiny'));
        self::assertSame(403, $this->call($this->cfg(), ''));
        self::assertSame(403, $this->call($this->cfg(), hash('sha256', self::KEY)), 'otisk z cfg.php není klíč');
    }

    public function testSpatneDatum(): void
    {
        foreach (['?od=2026-02-30', '?do=1.12.2026', '?od[]=2026-01-01'] as $q) {
            self::assertSame(400, $this->call($this->cfg(), self::KEY, $q), $q);
        }
    }

    public function testRadekStornovaneFaktury(): void
    {
        $r = AccountingExport::row(['id' => '7', 'varsymbol' => '2026265', 'invoice_type' => 'invoice', 'status' => 'cancelled',
            'issue_date' => '2026-09-01', 'tax_date' => null, 'total_with_vat' => '1210.10', 'advance_paid_amount' => '0.00',
            'reverse_charge' => 0, 'cancelled_at' => '2026-09-01 10:00:00', 'currency' => 'CZK', 'company_name' => 'Alfa']);
        // jména na drátě: tentýž tvar čte účetní program (UctoStepanovi, docs/kontrakty/myinvoice-ucetnictvi-faktury.json)
        self::assertSame(['id', 'cislo', 'druh', 'stornovano', 'datum_storna', 'datum_vystaveni', 'duzp', 'celkem', 'mena',
            'odecteno_zaloh', 'preneseni_dph', 'odberatel'], array_keys($r));
        self::assertSame([7, '2026265', 'faktura', true, '2026-09-01', '1210.10', false],
            [$r['id'], $r['cislo'], $r['druh'], $r['stornovano'], $r['datum_storna'], $r['celkem'], $r['preneseni_dph']]);
    }
}
