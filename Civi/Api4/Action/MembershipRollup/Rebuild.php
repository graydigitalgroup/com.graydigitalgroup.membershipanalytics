<?php

namespace Civi\Api4\Action\MembershipRollup;

/**
 * Rebuild the materialized membership rollup from the snapshot.
 *
 * Writes one row per period_end × membership_type_id × status_bucket with members (all statuses) and
 * the counted-as-member subset. Replaces the whole table each run (safe to run repeatedly). Called by
 * the refresh pipeline after the snapshot is current, and once on deploy to backfill — the backfill
 * and the routine refresh are the same full rebuild, because the snapshot already holds every period.
 *
 * Pre-aggregating here lets the period-comparison reports self-join a few thousand indexed rows
 * instead of re-scanning the whole snapshot on every page query.
 */
class Rebuild extends \Civi\Api4\Generic\AbstractAction {

  public function _run(\Civi\Api4\Generic\Result $result) {
    \CRM_Core_DAO::executeQuery('TRUNCATE TABLE civicrm_membership_rollup');
    \CRM_Core_DAO::executeQuery(
      'INSERT INTO civicrm_membership_rollup
         (period_end, fiscal_year, calendar_year, membership_type_id, status_bucket, members, counted)
       SELECT s.period_end, s.fiscal_year, s.calendar_year, s.membership_type_id, s.status_bucket,
              COUNT(*), COALESCE(SUM(s.counts_as_member), 0)
       FROM civicrm_membership_snapshot s
       GROUP BY s.period_end, s.fiscal_year, s.calendar_year, s.membership_type_id, s.status_bucket'
    );

    $result[] = [
      'rows' => (int) \CRM_Core_DAO::singleValueQuery('SELECT COUNT(*) FROM civicrm_membership_rollup'),
    ];
  }

}
