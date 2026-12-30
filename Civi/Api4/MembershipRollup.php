<?php

namespace Civi\Api4;

/**
 * Membership Rollup — a generic pre-aggregated count of members per period and type (SQL View).
 *
 * One row per (period_end, fiscal_year, membership_type_id, counts_as_member) holding
 * members = COUNT(DISTINCT membership_id) from the monthly snapshot. It carries no comparison logic;
 * it is a small, reusable base that SearchKit builds period reports on:
 *  - year-over-year: self-join on period_end = prior.period_end + 1 year (filtered to the fiscal
 *    year-end month), then read the two `members` columns.
 *  - month-over-month: self-join on period_end = prior.period_end + 1 month.
 *  - plain rollups: group by / filter on the dimension columns.
 *
 * Pre-aggregating here (a few hundred rows instead of the whole snapshot) is what keeps those
 * self-joins fast: the join is one-to-one on the shifted period rather than a fan-out over every
 * member row with a COUNT(DISTINCT) on top.
 *
 * Client-agnostic: every membership type and both counted/non-counted populations are present; a
 * report filters to the set it needs.
 *
 * @searchable secondary
 * @package Civi\Api4
 */
class MembershipRollup extends Generic\SqlView {

  protected static function getEntityTitle(bool $plural = FALSE): string {
    return $plural ? ts('Membership Rollups') : ts('Membership Rollup');
  }

  /**
   * Aggregate counts only — no contact-level data.
   */
  public static function permissions() {
    $permissions = parent::permissions();
    $permissions['get'] = ['access CiviCRM'];
    return $permissions;
  }

  /**
   * Rebuild the view on cache rebuild. Guard on the snapshot table existing so a flush on a fresh
   * deploy (before the membershipanalytics snapshot table is created) does not fail on a missing
   * object; the next flush builds it once the table is present.
   *
   * @internal
   */
  public static function _on_civi_api4_entityTypes(\Civi\Core\Event\GenericHookEvent $event): void {
    if (!\CRM_Core_DAO::singleValueQuery("SHOW TABLES LIKE 'civicrm_membership_snapshot'")) {
      return;
    }
    $viewName = static::viewName();
    $selects = [];
    foreach (static::viewSelect() as $field) {
      $selects[] = "{$field['select']} AS `{$field['name']}`";
    }
    $select = implode(', ', $selects);
    $from = static::viewFrom();
    \CRM_Core_DAO::executeQuery("CREATE OR REPLACE VIEW `$viewName` AS SELECT $select $from");
  }

  protected static function viewSelect(): array {
    return [
      // Deterministic surrogate key for the (period_end, type, counts_as_member) grain. TO_DAYS keeps
      // each period 1000 apart, so type*2 + counts (always < 1000) can never cross a period boundary.
      ['select' => '(TO_DAYS(s.period_end) * 1000 + s.membership_type_id * 2 + s.counts_as_member)', 'name' => 'id', 'data_type' => 'Integer'],
      ['select' => 's.period_end', 'name' => 'period_end', 'data_type' => 'Date', 'title' => ts('Period End')],
      ['select' => 's.fiscal_year', 'name' => 'fiscal_year', 'original_field' => 'MembershipSnapshot.fiscal_year'],
      ['select' => 's.membership_type_id', 'name' => 'membership_type_id', 'original_field' => 'MembershipSnapshot.membership_type_id'],
      ['select' => 's.counts_as_member', 'name' => 'counts_as_member', 'data_type' => 'Boolean', 'title' => ts('Counts As Member')],
      ['select' => 'COUNT(DISTINCT s.membership_id)', 'name' => 'members', 'data_type' => 'Integer', 'title' => ts('Members')],
    ];
  }

  protected static function viewFrom(): string {
    return 'FROM civicrm_membership_snapshot s
      GROUP BY s.period_end, s.fiscal_year, s.membership_type_id, s.counts_as_member';
  }

}
