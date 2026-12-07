<?php
declare(strict_types=1);

namespace AryaHub\Modules\Analytics;

use AryaHub\Core\Clock;
use AryaHub\Http\ApiController;
use AryaHub\Http\HttpException;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;
use AryaHub\Modules\Audit\AuditLog;

/**
 * GET /api/admin/export/{dataset}?from=&to=&format=csv|json&bom=0|1 (admin only, rate limited by the route).
 * student_weekly also takes minStudents (default 5, at least 1); the number used is audited.
 * Validation and the row count happen before anything is sent, so every refusal is a normal JSON error. Each export is written to
 * the audit log (who, dataset, window, format, row count); the data itself never is.
 * The file is built completely before it is sent, with its exact Content-Length (see Response::download).
 */
final class ExportController extends ApiController
{
    public function __construct(private readonly DatasetExporter $exporter, private readonly AuditLog $audit) {}

    public function export(Request $r, array $p): Response
    {
        $dataset = (string) ($p['dataset'] ?? '');
        if (!array_key_exists($dataset, DatasetExporter::COLUMNS)) { throw HttpException::notFound('Unknown dataset.'); }
        $q = Validator::query($r->query, [
            'from' => ['type' => 'string', 'max' => 40], 'to' => ['type' => 'string', 'max' => 40],
            'format' => ['type' => 'string', 'enum' => ['csv', 'json']], 'bom' => ['type' => 'int', 'min' => 0, 'max' => 1],
        ] + ($dataset === 'student_weekly' ? ['minStudents' => ['type' => 'int', 'min' => 1, 'max' => 1000]] : []));
        $minStudents = $q['minStudents'] ?? DatasetExporter::K_ANONYMITY;
        [$from, $to] = DatasetExporter::range($q['from'] ?? null, $q['to'] ?? null);
        $format = $q['format'] ?? 'csv';
        $bom = ($q['bom'] ?? 0) === 1;
        if ($bom && $format !== 'csv') { throw HttpException::validation([['field' => 'bom', 'message' => 'The byte-order mark is only for CSV.']]); }

        $this->exporter->assertAvailable($dataset);
        $rows = $this->exporter->count($dataset, $from, $to, $minStudents);
        if ($rows > $this->exporter->maxRows()) {
            throw new HttpException(422, 'EXPORT_TOO_LARGE', 'This export would have ' . $rows . ' rows; the limit is ' . $this->exporter->maxRows() . '. Choose a shorter range.',
                [['field' => 'from', 'message' => 'Too many rows for one export.']]);
        }
        $this->audit->audit($this->me($r)->userId, 'dataset.exported', 'dataset', $dataset,
            ['from' => Clock::iso($from), 'to' => Clock::iso($to), 'format' => $format, 'rows' => $rows]
                + ($dataset === 'student_weekly' ? ['minStudents' => $minStudents] : []));

        $res = Response::download(
            fn(callable $write) => $this->exporter->write($dataset, $from, $to, $format, $bom, $rows, $write, $minStudents),
            $format === 'csv' ? 'text/csv; charset=utf-8' : 'application/json; charset=utf-8',
        );
        $name = 'aryahub-' . $dataset . '-' . substr($from, 0, 10) . '_' . substr($to, 0, 10) . '.' . $format;
        $res->headers['Content-Disposition'] = 'attachment; filename="' . $name . '"';
        $res->headers['X-Export-Rows'] = (string) $rows;
        return $res;
    }
}
