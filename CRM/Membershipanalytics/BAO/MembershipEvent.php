<?php
declare(strict_types = 1);

use CRM_Membershipanalytics_ExtensionUtil as E;

final class CRM_Membershipanalytics_BAO_MembershipEvent extends CRM_Membershipanalytics_DAO_MembershipEvent {

  /**
   * Status buckets that count toward membership. Returning into one of these from a
   * dropped/archived/lapsed state is an entry; leaving one is an exit.
   */
  public static function countingBuckets(): array {
    return ['new' => 1, 'current' => 1, 'grace' => 1];
  }

  /**
   * Classify a single membership-log transition into an analytics event.
   *
   * Shared by the batch backfill (which walks every log row) and the live post-hook
   * (which translates the newest one), so a captured event and a rebuilt event are
   * identical. Returns NULL when the transition is not a meaningful change (same status
   * and type), otherwise a tuple:
   *   [eventTypeName, fromStatusId|null, toStatusId|null, fromTypeId|null, toTypeId|null]
   *
   * @param int|null $prevStatusId NULL for a membership's first log row (a join).
   * @param int|null $prevTypeId
   * @param int $newStatusId
   * @param int $newTypeId
   * @param array $classification status_id => bucket, from Config::getStatusClassification().
   * @param string|null $prevEndDate The log row's prior end_date (for renewed/continued detection).
   * @param string|null $newEndDate The log row's new end_date.
   */
  public static function classifyTransition(?int $prevStatusId, ?int $prevTypeId, int $newStatusId, int $newTypeId, array $classification, ?string $prevEndDate = NULL, ?string $newEndDate = NULL): ?array {
    if ($prevStatusId === NULL) {
      return ['joined', NULL, $newStatusId, NULL, $newTypeId];
    }
    if ($prevTypeId !== $newTypeId) {
      return ['type_change', $prevStatusId, $newStatusId, $prevTypeId, $newTypeId];
    }
    if ($prevStatusId !== $newStatusId) {
      $counting = self::countingBuckets();
      $prevBucket = $classification[$prevStatusId] ?? 'lapsed';
      $newBucket = $classification[$newStatusId] ?? 'lapsed';
      if ($newBucket === 'dropped') {
        $et = 'dropped';
      }
      elseif ($newBucket === 'archived') {
        $et = 'archived';
      }
      elseif (isset($counting[$newBucket]) && $prevBucket === 'archived') {
        $et = 'reinstated';
      }
      elseif (isset($counting[$newBucket]) && in_array($prevBucket, ['dropped', 'lapsed', 'cancelled'], TRUE)) {
        $et = 'reactivated';
      }
      else {
        $et = 'status_change';
      }
      return [$et, $prevStatusId, $newStatusId, NULL, NULL];
    }
    // Same status and type. A term extension while remaining a counting member is a renewal: the
    // membership paid forward for another term (end_date advanced). Only counts for a counting status
    // so an end_date shift on a lapsed/pending row is not mistaken for one. No-end types (Honorary,
    // Emeritus) have a NULL end_date and so never renew — they "continue", which is a year-end stock
    // state, not a log transition, and is derived elsewhere rather than captured here.
    $prevEnd = self::normalizeEndDate($prevEndDate);
    $newEnd = self::normalizeEndDate($newEndDate);
    if ($prevEnd !== NULL && $newEnd !== NULL && $newEnd > $prevEnd) {
      $newBucket = $classification[$newStatusId] ?? 'lapsed';
      if (isset(self::countingBuckets()[$newBucket])) {
        return ['renewed', $prevStatusId, $newStatusId, NULL, NULL];
      }
    }
    return NULL;
  }

  /**
   * Reduce a log end_date to a comparable YYYY-MM-DD, or NULL for an absent / zero date (a no-end term).
   */
  protected static function normalizeEndDate(?string $endDate): ?string {
    if ($endDate === NULL || $endDate === '' || strpos($endDate, '0000') === 0) {
      return NULL;
    }
    return substr($endDate, 0, 10);
  }

  /**
   * Capture the newest membership-log transition for a membership as a live event
   * (source = hook), so point-in-time reports (the as-of view and everything built on it)
   * stay current between the periodic backfills.
   *
   * Reads the two most recent log rows and classifies the latest one exactly as the
   * backfill would — core writes the log row before the Membership post hook fires, so by
   * now it reflects the new state. Does nothing when there is no meaningful change, or when
   * an event for this exact transition already exists (a repeated post, or one the backfill
   * already wrote), so live capture never double-counts.
   */
  public static function recordLiveEvent(int $membershipId): void {
    if ($membershipId <= 0) {
      return;
    }

    $rows = [];
    // Take c.id (not m.contact_id) so a hard-deleted contact yields NULL rather than a dangling id that
    // would fail the event's contact_id FK; the column is nullable for this reason.
    $dao = \CRM_Core_DAO::executeQuery(
      'SELECT ml.status_id AS sid, ml.membership_type_id AS tid, ml.end_date AS ed, ml.modified_date AS md, c.id AS cid
       FROM civicrm_membership_log ml
       LEFT JOIN civicrm_membership m ON m.id = ml.membership_id
       LEFT JOIN civicrm_contact c ON c.id = m.contact_id
       WHERE ml.membership_id = %1
       ORDER BY ml.id DESC
       LIMIT 2',
      [1 => [$membershipId, 'Integer']]
    );
    while ($dao->fetch()) {
      $rows[] = [
        'sid' => (int) $dao->sid,
        'tid' => (int) $dao->tid,
        'ed' => $dao->ed,
        'md' => $dao->md,
        'cid' => $dao->cid,
      ];
    }
    if (!$rows) {
      return;
    }
    $new = $rows[0];
    $prev = $rows[1] ?? NULL;

    $classification = \CRM_Membershipanalytics_Config::getStatusClassification();
    $event = self::classifyTransition(
      $prev['sid'] ?? NULL,
      $prev['tid'] ?? NULL,
      $new['sid'],
      $new['tid'],
      $classification,
      $prev['ed'] ?? NULL,
      $new['ed']
    );
    if ($event === NULL) {
      return;
    }
    [$etName, $fromS, $toS, $fromT, $toT] = $event;

    $sourceId = self::optionValue('membershipanalytics_source', 'hook');
    $eventTypeId = self::optionValue('membership_event_type', $etName);
    if (!$sourceId || !$eventTypeId) {
      // Option values not synced yet (fresh install before cache flush); skip rather than
      // write an event with source/type 0.
      return;
    }

    // Skip if this exact transition is already recorded — a repeated post for the same save,
    // or one the backfill wrote — so live capture and the backfill can coexist without
    // doubling. A backfill re-run clears hook events in its range and re-derives them, so
    // matching only needs to catch same-moment repeats here.
    $exists = \CRM_Core_DAO::singleValueQuery(
      'SELECT id FROM civicrm_membership_event
       WHERE membership_id = %1 AND effective_date = %2 AND event_type = %3 LIMIT 1',
      [
        1 => [$membershipId, 'Integer'],
        2 => [$new['md'], 'String'],
        3 => [$eventTypeId, 'Integer'],
      ]
    );
    if ($exists) {
      return;
    }

    $effDate = $new['md'];
    $cy = (int) substr((string) $effDate, 0, 4);
    $mo = (int) substr((string) $effDate, 5, 2);
    $dy = (int) substr((string) $effDate, 8, 2);
    $fys = \CRM_Membershipanalytics_Config::fiscalYearStart();
    $fy = ($mo > $fys['M'] || ($mo === $fys['M'] && $dy >= $fys['d'])) ? $cy + 1 : $cy;

    $cid = $new['cid'] !== NULL ? (string) (int) $new['cid'] : 'NULL';
    $sql = sprintf(
      "INSERT INTO civicrm_membership_event
        (membership_id, contact_id, membership_type_id, event_type, from_status_id, to_status_id,
         from_type_id, to_type_id, effective_date, fiscal_year, calendar_year, source, created_date)
       VALUES (%d,%s,%d,%d,%s,%s,%s,%s,'%s',%d,%d,%d,NOW())",
      $membershipId,
      $cid,
      $new['tid'],
      $eventTypeId,
      $fromS === NULL ? 'NULL' : (int) $fromS,
      $toS === NULL ? 'NULL' : (int) $toS,
      $fromT === NULL ? 'NULL' : (int) $fromT,
      $toT === NULL ? 'NULL' : (int) $toT,
      \CRM_Core_DAO::escapeString((string) $effDate),
      $fy,
      $cy,
      $sourceId
    );
    \CRM_Core_DAO::executeQuery($sql);
  }

  /**
   * name => stored integer value for an option group, statically cached.
   */
  protected static function optionValue(string $group, string $name): ?int {
    if (!isset(\Civi::$statics[__CLASS__]['ov'][$group])) {
      $map = [];
      $dao = \CRM_Core_DAO::executeQuery(
        'SELECT ov.name AS n, ov.value AS v
         FROM civicrm_option_value ov
         JOIN civicrm_option_group og ON og.id = ov.option_group_id
         WHERE og.name = %1',
        [1 => [$group, 'String']]
      );
      while ($dao->fetch()) {
        $map[$dao->n] = (int) $dao->v;
      }
      \Civi::$statics[__CLASS__]['ov'][$group] = $map;
    }
    return \Civi::$statics[__CLASS__]['ov'][$group][$name] ?? NULL;
  }

}
