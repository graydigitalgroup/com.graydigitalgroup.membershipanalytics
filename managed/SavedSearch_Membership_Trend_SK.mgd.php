<?php

use CRM_Membershipanalytics_ExtensionUtil as E;

// MembershipTrend, rebuilt in SearchKit on the generic MembershipRollup table instead of a dedicated
// per-report SQL view. The rollup is the pre-aggregated per-period count; this saved search self-joins
// it to the prior month and the prior year (one-to-one on the shifted period_end) and derives the MoM
// and YoY percentages with PCT_CHANGE. Same grain and figures as the civicrm_view_membership_trend
// view, but the comparison logic lives here where staff can clone or re-filter it.
//
// The prior-month / prior-year joins align on month-end with LAST_DAY(DATE_SUB(period_end, ...)):
// DATE_SUB alone keeps the same day number, which is not the prior month-end when the prior month has
// more days (e.g. Jun 30 - 1 month = May 30, not May 31), so LAST_DAY corrects it — matching how the
// MembershipTrend view aligns its self-joins.

return [
  [
    'name' => 'SavedSearch_Membership_Trend_SK',
    'entity' => 'SavedSearch',
    'cleanup' => 'unused',
    'update' => 'always',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'Membership_Trend_SK',
        'label' => E::ts('Membership Trend (SearchKit on rollup)'),
        'api_entity' => 'MembershipRollup',
        'api_params' => [
          'version' => 4,
          'select' => [
            'period_end',
            'fiscal_year',
            'membership_type_id:label',
            'status_bucket:label',
            'members',
            'counted',
            'pm.counted',
            'py.counted',
            'PCT_CHANGE(counted, pm.counted) AS mom_pct',
            'PCT_CHANGE(counted, py.counted) AS yoy_pct',
          ],
          'join' => [
            [
              'MembershipRollup AS pm',
              'LEFT',
              ['pm.membership_type_id', '=', 'membership_type_id'],
              ['pm.status_bucket', '=', 'status_bucket'],
              ['pm.period_end', '=', 'LAST_DAY(DATE_SUB(period_end, INTERVAL 1 MONTH))'],
            ],
            [
              'MembershipRollup AS py',
              'LEFT',
              ['py.membership_type_id', '=', 'membership_type_id'],
              ['py.status_bucket', '=', 'status_bucket'],
              ['py.period_end', '=', 'LAST_DAY(DATE_SUB(period_end, INTERVAL 1 YEAR))'],
            ],
          ],
          'orderBy' => ['period_end' => 'DESC', 'membership_type_id:label' => 'ASC', 'status_bucket:label' => 'ASC'],
        ],
      ],
      'match' => ['name'],
    ],
  ],
  [
    'name' => 'SavedSearch_Membership_Trend_SK_SearchDisplay_Table',
    'entity' => 'SearchDisplay',
    'cleanup' => 'unused',
    'update' => 'always',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'Membership_Trend_SK_Table',
        'label' => E::ts('Membership Trend (SearchKit on rollup)'),
        'saved_search_id.name' => 'Membership_Trend_SK',
        'type' => 'table',
        'settings' => [
          'description' => NULL,
          'sort' => [['period_end', 'DESC'], ['membership_type_id:label', 'ASC'], ['status_bucket:label', 'ASC']],
          'limit' => 50,
          'pager' => [],
          'placeholder' => 5,
          'columns' => [
            ['type' => 'field', 'key' => 'period_end', 'dataType' => 'Date', 'label' => E::ts('Period End'), 'sortable' => TRUE],
            ['type' => 'field', 'key' => 'membership_type_id:label', 'dataType' => 'String', 'label' => E::ts('Category'), 'sortable' => TRUE],
            ['type' => 'field', 'key' => 'status_bucket:label', 'dataType' => 'String', 'label' => E::ts('Status Bucket'), 'sortable' => TRUE],
            ['type' => 'field', 'key' => 'counted', 'dataType' => 'Integer', 'label' => E::ts('Counted'), 'sortable' => TRUE],
            ['type' => 'field', 'key' => 'pm.counted', 'dataType' => 'Integer', 'label' => E::ts('Prev Month'), 'sortable' => TRUE],
            ['type' => 'field', 'key' => 'py.counted', 'dataType' => 'Integer', 'label' => E::ts('Prev Year'), 'sortable' => TRUE],
            ['type' => 'field', 'key' => 'mom_pct', 'dataType' => 'Float', 'label' => E::ts('MoM %'), 'sortable' => TRUE],
            ['type' => 'field', 'key' => 'yoy_pct', 'dataType' => 'Float', 'label' => E::ts('YoY %'), 'sortable' => TRUE],
          ],
          'actions' => FALSE,
          'classes' => ['table', 'table-striped'],
        ],
      ],
      'match' => ['saved_search_id', 'name'],
    ],
  ],
];
