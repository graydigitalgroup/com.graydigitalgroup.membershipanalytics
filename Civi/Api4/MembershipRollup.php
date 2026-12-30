<?php
declare(strict_types = 1);

namespace Civi\Api4;

/**
 * MembershipRollup entity.
 *
 * Materialized per-period member counts by category and status bucket (see
 * schema/MembershipRollup.entityType.php). A small, reusable base that SearchKit period reports
 * self-join to a shifted period:
 *  - year-over-year:  join on period_end = DATE_SUB(period_end, INTERVAL 1 YEAR)
 *  - month-over-month: join on period_end = DATE_SUB(period_end, INTERVAL 1 MONTH)
 *    (period_end is always a month-end, so DATE_SUB lands on the prior month-end without LAST_DAY)
 *
 * Rebuilt from the snapshot by MembershipRollup.Rebuild — on deploy and by the monthly refresh job —
 * so reports read these indexed rows instead of re-aggregating the snapshot on every page query.
 *
 * Provided by the com.graydigitalgroup.membershipanalytics extension.
 *
 * @package Civi\Api4
 */
class MembershipRollup extends Generic\DAOEntity {

  /**
   * Aggregate counts only — no contact-level data.
   */
  public static function permissions() {
    $permissions = parent::permissions();
    $permissions['get'] = ['access CiviCRM'];
    return $permissions;
  }

}
