<?php

declare(strict_types=1);

namespace MyInvoice\Action\Invoice;

use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Export\AccountingExport;
use MyInvoice\Service\IpMatcher;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Strojový přístup účetního programu, jen čtení:
 *
 *   GET /api/public/ucetnictvi/faktury[?od=YYYY-MM-DD][&do=YYYY-MM-DD]
 *   X-Ucetnictvi-Key: <klíč>
 *
 * Bez session (cesta pod /api/public/), místo ní klíč v hlavičce. V cfg.php je jen jeho SHA-256
 * (`accounting_export.key_sha256`) a IČO jediného dodavatele, jehož faktury se vydají
 * (`accounting_export.supplier_ic`). Dodavatele volající nevybírá: `X-Supplier-Id` ani
 * `supplier_id` se tu nečtou. Bez nastavení je přístup vypnutý (404).
 */
final class AccountingExportAction
{
    public const HEADER = 'X-Ucetnictvi-Key';

    public function __construct(
        private readonly Config $config,
        private readonly AccountingExport $export,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function __invoke(Request $request, Response $response): Response
    {
        $hash = strtolower((string) $this->config->get('accounting_export.key_sha256', ''));
        $ic   = (string) $this->config->get('accounting_export.supplier_ic', '');
        if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1 || $ic === '') {
            return Json::error($response, 'not_found', 'Přístup účetního programu není zapnutý.', 404);
        }
        if (!self::keyMatches($request->getHeaderLine(self::HEADER), $hash)) {
            return Json::error($response, 'forbidden', 'Neplatný klíč účetního programu.', 403);
        }

        $q = $request->getQueryParams();
        $range = [];
        foreach (['od', 'do'] as $name) {
            $value = $q[$name] ?? '';
            if ($value === '') { $range[] = null; continue; }
            if (!is_string($value) || !AccountingExport::isDate($value)) {
                return Json::error($response, 'validation_failed', "Parametr $name musí být datum YYYY-MM-DD.", 400);
            }
            $range[] = $value;
        }

        $supplierId = $this->export->supplierIdByIc($ic);
        if ($supplierId === null) {
            return Json::error($response, 'supplier_not_found', "Dodavatel s IČO $ic není, nebo není jen jeden.", 409);
        }

        $data = $this->export->export($supplierId, $ic, $range[0], $range[1]);

        $this->logger->log('invoices.accounting_export', null, null, null, [
            'od' => $range[0], 'do' => $range[1], 'count' => count($data['doklady']),
        ], $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'), $supplierId);

        return Json::ok($response, $data);
    }

    public static function keyMatches(string $key, string $sha256): bool
    {
        return $key !== '' && hash_equals($sha256, hash('sha256', $key));
    }
}
