<?php
declare(strict_types=1);

namespace AryaHub\Modules\Academic;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;
use AryaHub\Modules\Audit\AuditLog;

/** One change applied to several items at once, all or nothing, with one audit row per item. */
final class BulkController
{
    private const DATE_COLUMN = ['assignments' => 'due_at', 'exams' => 'exam_at'];

    public function __construct(private readonly Database $db, private readonly AuditLog $audit) {}

    public function run(Request $r): Response
    {
        $actor = $r->principal ?? throw HttpException::unauthorized();
        $in = Validator::validate($r->json(), [
            'entity' => ['type' => 'string', 'required' => true, 'enum' => ImportService::ENTITIES],
            'action' => ['type' => 'string', 'required' => true, 'enum' => ['archive', 'publish', 'setDate', 'shiftDays']],
            'ids' => ['type' => 'any', 'required' => true],
            'date' => ['type' => 'string', 'max' => 40],
            'days' => ['type' => 'int', 'min' => -365, 'max' => 365],
        ]);
        $entity = $in['entity'];
        $action = $in['action'];
        $invalid = static fn(string $field, string $message): HttpException => HttpException::validation([['field' => $field, 'message' => $message]]);

        $ids = $in['ids'];
        if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > 200) { throw $invalid('ids', 'Send between 1 and 200 ids.'); }
        foreach ($ids as $id) { if (!is_string($id) || !Ids::isUuid($id)) { throw $invalid('ids', 'Unknown id in list.'); } }
        $ids = array_values(array_unique($ids));

        $dated = isset(self::DATE_COLUMN[$entity]);
        if ($action === 'publish' && in_array($entity, ['subjects', 'topics'], true)) { throw $invalid('action', 'Not available for this kind.'); }
        if (in_array($action, ['setDate', 'shiftDays'], true) && !$dated) { throw $invalid('action', 'Not available for this kind.'); }
        $date = null;
        if ($action === 'setDate') { $date = Clock::parseIso($in['date'] ?? '') ?? throw $invalid('date', 'Use an ISO date-time.'); }
        if ($action === 'shiftDays' && ($in['days'] ?? 0) === 0) { throw $invalid('days', 'Give a number of days.'); }

        $changed = $this->db->transaction(function () use ($entity, $action, $ids, $date, $in, $actor): int {
            $now = Clock::db();
            $changed = 0;
            foreach ($ids as $id) {
                $row = $this->db->one("SELECT * FROM $entity WHERE id = ?", [$id]) ?? throw HttpException::notFound('Not found.');
                $cols = [];
                if ($action === 'archive') {
                    $cols['status'] = 'archived';
                    if (in_array($entity, ['assignments', 'resources'], true)) { $cols['archived_at'] = $now; }
                } elseif ($action === 'publish') {
                    $cols['status'] = 'published';
                    if (in_array($entity, ['assignments', 'resources'], true)) { $cols['archived_at'] = null; }
                    if ($entity === 'assignments' && $row['assigned_at'] === null) { $cols['assigned_at'] = $now; }
                } elseif ($action === 'setDate') {
                    $cols[self::DATE_COLUMN[$entity]] = $date;
                } else {
                    $old = $row[self::DATE_COLUMN[$entity]];
                    if ($old === null) { continue; }   // an assignment without a deadline has nothing to move
                    $cols[self::DATE_COLUMN[$entity]] = Clock::db((new \DateTimeImmutable($old, new \DateTimeZone('UTC')))->modify(sprintf('%+d days', $in['days'])));
                }
                $cols['updated_at'] = $now;
                $set = implode(', ', array_map(static fn(string $c): string => "$c = ?", array_keys($cols)));
                $this->db->exec("UPDATE $entity SET $set WHERE id = ?", [...array_values($cols), $id]);
                $this->audit->audit($actor->userId, $entity . '.updated', rtrim($entity, 's'), $id, ['via' => 'bulk', 'action' => $action]);
                $changed++;
            }
            return $changed;
        });
        return Response::json(['changed' => $changed]);
    }
}
