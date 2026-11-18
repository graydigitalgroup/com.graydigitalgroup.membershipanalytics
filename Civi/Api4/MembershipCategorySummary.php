<?php

namespace Civi\Api4;

/**
 * Membership Category Summary — the executive "By the Numbers" row per category (SQL View).
 *
 * One row per fiscal_year × membership_type_id giving the at-a-glance figures leadership reads:
 * opening, current, new, renewed, continued, transfers in/out, dropped, archived, net change and
 * percent change. It is a thin composition of two existing views, so there is no new counting logic
 * here and both stay the single source of truth:
 *  - MembershipReconciliationNet (civicrm_view_membership_reconciliation_net) — opening, current,
 *    entered (new/reactivated/reinstated), transfers in/out, exited (dropped/archived/other), net.
 *  - MembershipRenewal (civicrm_view_membership_renewal) — the retained population split into
 *    renewed (paid renewal) vs continued (carried forward, no paid renewal).
 *
 * This is the fiscal year-end grain. An as-of-any-date view (hybrid: month-end snapshot + live exact
 * date) is a separate, later addition; this one answers the year-end executive dashboard.
 *
 * Client-agnostic: it summarises every membership type; a report filters to its reportable set.
 *
 * @searchable secondary
 * @package Civi\Api4
 */
class MembershipCategorySummary extends Generic\SqlView {

  protected static function getEntityTitle(bool $plural = FALSE): string {
    return $plural ? ts('Membership Category Summaries') : ts('Membership Category Summary');
  }

  /**
   * Aggregate counts by category and fiscal year only — no contact-level data.
   */
  public static function permissions() {
    $permissions = parent::permissions();
    $permissions['get'] = ['access CiviCRM'];
    return $permissions;
  }

  /**
   * Rebuild the view atomically on cache rebuild (single CREATE OR REPLACE, mirrors the siblings).
   *
   * Depends on the two source views. If either does not exist yet (a flush that runs before they are
   * (re)built on a fresh deploy), leave the view as-is rather than failing on a missing object; the
   * next flush rebuilds it once the sources are present.
   *
   * @internal
   */
  public static function _on_civi_api4_entityTypes(\Civi\Core\Event\GenericHookEvent $event): void {
    if (!\CRM_Core_DAO::singleValueQuery("SHOW TABLES LIKE 'civicrm_view_membership_reconciliation_net'")
        || !\CRM_Core_DAO::singleValueQuery("SHOW TABLES LIKE 'civicrm_view_membership_renewal'")) {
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
      // Deterministic surrogate id (fiscal_year × category is the grain). A plain expression, not a
      // window, so an outer filter can push into the view instead of materializing it every query.
      ['select' => '(recon.fiscal_year * 1000 + recon.membership_type_id)', 'name' => 'id', 'data_type' => 'Integer'],
      ['select' => 'recon.fiscal_year', 'name' => 'fiscal_year', 'original_field' => 'MembershipSnapshot.fiscal_year'],
      ['select' => 'recon.fiscal_year_end', 'name' => 'fiscal_year_end', 'data_type' => 'Date', 'title' => ts('Fiscal Year End')],
      ['select' => 'recon.membership_type_id', 'name' => 'membership_type_id', 'original_field' => 'MembershipSnapshot.membership_type_id'],
      ['select' => 'recon.opening', 'name' => 'opening', 'data_type' => 'Integer', 'title' => ts('Opening')],
      ['select' => 'recon.current_count', 'name' => 'current_count', 'data_type' => 'Integer', 'title' => ts('Current')],
      ['select' => 'recon.entered_new', 'name' => 'entered_new', 'data_type' => 'Integer', 'title' => ts('New')],
      ['select' => 'COALESCE(ren.renewed, 0)', 'name' => 'renewed', 'data_type' => 'Integer', 'title' => ts('Renewed')],
      ['select' => 'COALESCE(ren.continued, 0)', 'name' => 'continued', 'data_type' => 'Integer', 'title' => ts('Continued')],
      ['select' => 'recon.entered_reactivated', 'name' => 'entered_reactivated', 'data_type' => 'Integer', 'title' => ts('Reactivated')],
      ['select' => 'recon.entered_reinstated', 'name' => 'entered_reinstated', 'data_type' => 'Integer', 'title' => ts('Reinstated')],
      ['select' => 'recon.transfer_in', 'name' => 'transfer_in', 'data_type' => 'Integer', 'title' => ts('Transfers In')],
      ['select' => 'recon.transfer_out', 'name' => 'transfer_out', 'data_type' => 'Integer', 'title' => ts('Transfers Out')],
      ['select' => 'recon.exited_dropped', 'name' => 'exited_dropped', 'data_type' => 'Integer', 'title' => ts('Dropped')],
      ['select' => 'recon.exited_archived', 'name' => 'exited_archived', 'data_type' => 'Integer', 'title' => ts('Archived')],
      ['select' => 'recon.exited_other', 'name' => 'exited_other', 'data_type' => 'Integer', 'title' => ts('Exited (Other)')],
      ['select' => '(recon.current_count - recon.opening)', 'name' => 'net_change', 'data_type' => 'Integer', 'title' => ts('Net Change')],
      // Percent change vs opening; NULL when opening is 0 so the display can show a dash rather than a
      // misleading 0% or a divide error.
      ['select' => 'ROUND(CASE WHEN recon.opening > 0 THEN (recon.current_count - recon.opening) / recon.opening * 100 ELSE NULL END, 1)', 'name' => 'pct_change', 'data_type' => 'Float', 'title' => ts('% Change')],
    ];
  }

  protected static function viewFrom(): string {
    return "FROM civicrm_view_membership_reconciliation_net recon
      LEFT JOIN civicrm_view_membership_renewal ren
        ON ren.fiscal_year = recon.fiscal_year
       AND ren.membership_type_id = recon.membership_type_id
      WHERE MONTH(recon.fiscal_year_end) = 10";
  }

}
