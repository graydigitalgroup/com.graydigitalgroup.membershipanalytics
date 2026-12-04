<?php

namespace Civi\Api4\Action\MembershipMovement;

use CRM_Membershipanalytics_Config as Config;

/**
 * Compute net membership movement per category between a Base date and an End date.
 *
 * See \Civi\Api4\MembershipMovement for the model. Returns one record per membership_type_id; the caller
 * filters to its reportable categories and applies select/where/orderBy (handled by BasicGetAction).
 */
class Get extends \Civi\Api4\Generic\BasicGetAction {

  /**
   * Opening boundary (inclusive). The counted population at this date is the "opening" column, and the
   * movement window is (Base, End]. Any parseable date; time is taken as end of day.
   *
   * @var string
   */
  protected $baseDate;

  /**
   * End boundary (inclusive). The counted population here is the "current" column.
   *
   * @var string
   */
  protected $endDate;

  protected function getRecords() {
    $base = $this->normalizeDate($this->baseDate);
    $end = $this->normalizeDate($this->endDate);
    if (!$base || !$end) {
      throw new \CRM_Core_Exception('MembershipMovement requires baseDate and endDate as parseable dates.');
    }
    // End-of-day so a date given without a time includes everything stamped that day.
    $baseAt = $base . ' 23:59:59';
    $endAt = $end . ' 23:59:59';

    // Reason status ids come from the ext settings (same mapping the materialized fact uses), never
    // hard-coded. Counting statuses are whatever the snapshot flags as counts_as_member.
    $entry = Config::entryReasonStatusIds();
    $exit = Config::exitReasonStatusIds();
    $list = fn($ids) => ($ids = array_filter(array_map('intval', (array) $ids))) ? implode(',', $ids) : '-1';
    $react = $list($entry['reactivated'] ?? []);
    $reinst = $list($entry['reinstated'] ?? []);
    $drop = $list($exit['dropped'] ?? []);
    $arch = $list($exit['archived'] ?? []);
    $counting = 'SELECT DISTINCT status_id FROM civicrm_membership_snapshot WHERE counts_as_member = 1';

    $sql = "
      WITH
      base AS (
        SELECT membership_id AS mid, membership_type_id AS t
        FROM civicrm_view_membership_as_of
        WHERE counted = 1 AND valid_from <= '$baseAt' AND valid_to > '$baseAt'
      ),
      cur AS (
        SELECT membership_id AS mid, membership_type_id AS t
        FROM civicrm_view_membership_as_of
        WHERE counted = 1 AND valid_from <= '$endAt' AND valid_to > '$endAt'
      ),
      j AS (
        SELECT COALESCE(b.mid, c.mid) AS mid, b.t AS bt, c.t AS ct
        FROM base b LEFT JOIN cur c ON c.mid = b.mid
        UNION
        SELECT c.mid, b.t, c.t
        FROM cur c LEFT JOIN base b ON b.mid = c.mid
      ),
      -- Reason follows the membership's status at the relevant boundary (matching the materialized fact,
      -- which reads the prior year-end status for entries and the next year-end status for exits), not the
      -- in-between crossing event: a drop that later becomes an archive reads as archived at a later End.
      base_status AS (
        SELECT mid, st FROM (
          SELECT e.membership_id AS mid, e.to_status_id AS st,
                 ROW_NUMBER() OVER (PARTITION BY e.membership_id ORDER BY e.effective_date DESC, e.id DESC) AS rn
          FROM civicrm_membership_event e
          WHERE e.effective_date <= '$baseAt'
        ) z WHERE rn = 1
      ),
      end_status AS (
        SELECT mid, st FROM (
          SELECT e.membership_id AS mid, e.to_status_id AS st,
                 ROW_NUMBER() OVER (PARTITION BY e.membership_id ORDER BY e.effective_date DESC, e.id DESC) AS rn
          FROM civicrm_membership_event e
          WHERE e.effective_date <= '$endAt'
        ) z WHERE rn = 1
      ),
      flows AS (
        SELECT bt AS t, 'opening' AS flow, NULL AS reason FROM j WHERE bt IS NOT NULL
        UNION ALL
        SELECT ct, 'current', NULL FROM j WHERE ct IS NOT NULL
        UNION ALL
        SELECT j.ct, 'entered',
          CASE WHEN bs.st IN ($react) THEN 'reactivated'
               WHEN bs.st IN ($reinst) THEN 'reinstated'
               ELSE 'new' END
        FROM j LEFT JOIN base_status bs ON bs.mid = j.mid
        WHERE j.bt IS NULL AND j.ct IS NOT NULL
        UNION ALL
        SELECT j.bt, 'exited',
          CASE WHEN es.st IN ($drop) THEN 'dropped'
               WHEN es.st IN ($arch) THEN 'archived'
               ELSE 'other' END
        FROM j LEFT JOIN end_status es ON es.mid = j.mid
        WHERE j.bt IS NOT NULL AND j.ct IS NULL
        UNION ALL
        SELECT bt, 'transfer_out', NULL FROM j WHERE bt IS NOT NULL AND ct IS NOT NULL AND bt <> ct
        UNION ALL
        SELECT ct, 'transfer_in', NULL FROM j WHERE bt IS NOT NULL AND ct IS NOT NULL AND bt <> ct
      )
      SELECT t AS membership_type_id,
        SUM(flow = 'opening') AS opening,
        SUM(flow = 'entered') AS entered,
        SUM(flow = 'entered' AND reason = 'new') AS entered_new,
        SUM(flow = 'entered' AND reason = 'reactivated') AS entered_reactivated,
        SUM(flow = 'entered' AND reason = 'reinstated') AS entered_reinstated,
        SUM(flow = 'transfer_in') AS transfer_in,
        SUM(flow = 'transfer_out') AS transfer_out,
        SUM(flow = 'exited') AS exited,
        SUM(flow = 'exited' AND reason = 'dropped') AS exited_dropped,
        SUM(flow = 'exited' AND reason = 'archived') AS exited_archived,
        SUM(flow = 'exited' AND reason = 'other') AS exited_other,
        SUM(flow = 'current') AS current_count
      FROM flows
      WHERE t IS NOT NULL
      GROUP BY t
    ";

    $dao = \CRM_Core_DAO::executeQuery($sql);
    $intCols = [
      'opening', 'entered', 'entered_new', 'entered_reactivated', 'entered_reinstated',
      'transfer_in', 'transfer_out', 'exited', 'exited_dropped', 'exited_archived',
      'exited_other', 'current_count',
    ];
    $records = [];
    while ($dao->fetch()) {
      $row = ['membership_type_id' => (int) $dao->membership_type_id];
      foreach ($intCols as $c) {
        $row[$c] = (int) $dao->$c;
      }
      $row['net_change'] = $row['current_count'] - $row['opening'];
      $records[] = $row;
    }
    return $records;
  }

  /**
   * Accept any parseable date and reduce it to Y-m-d; reject anything unparseable.
   */
  private function normalizeDate($value): ?string {
    if (empty($value)) {
      return NULL;
    }
    $ts = strtotime((string) $value);
    return $ts ? date('Y-m-d', $ts) : NULL;
  }

}
