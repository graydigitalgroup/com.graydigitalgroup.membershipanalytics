<?php

use CRM_Membershipanalytics_ExtensionUtil as E;

// Year-over-year members by category, built entirely in SearchKit on the generic MembershipRollup
// view (a pre-aggregated count per period/type) self-joined to the prior fiscal year. There is no
// per-report SQL view: the rollup is the reusable base, and the comparison + percent live in the
// saved search. PCT_CHANGE(members, prior.members) gives the clean % column; (members /
// prior.members) would give the no-function ratio. Clone or re-filter in SearchKit for other periods
// (swap the join to INTERVAL 1 MONTH for month-over-month) or other dimensions.
//
// Note: the earliest fiscal years in the snapshot have no complete prior year-end to compare against,
// so their % reads as blank or inflated. Add a `fiscal_year >=` filter in the display to hide that
// partial-history head if the data does not start on a fiscal-year boundary.

$fys = \CRM_Membershipanalytics_Config::fiscalYearStart();
$fyEndMonth = ((int) $fys['M'] === 1) ? 12 : ((int) $fys['M']) - 1;

return [
  [
    'name' => 'SavedSearch_Membership_YoY',
    'entity' => 'SavedSearch',
    'cleanup' => 'unused',
    'update' => 'always',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'Membership_YoY',
        'label' => E::ts('Members Year-over-Year (by category)'),
        'api_entity' => 'MembershipRollup',
        'api_params' => [
          'version' => 4,
          'select' => [
            'fiscal_year',
            'membership_type_id:label',
            'members',
            'prior.members',
            'PCT_CHANGE(members, prior.members) AS yoy_pct',
          ],
          'where' => [
            ['counts_as_member', '=', TRUE],
            ['MONTH(period_end)', '=', $fyEndMonth],
          ],
          'join' => [
            [
              'MembershipRollup AS prior',
              'LEFT',
              ['prior.period_end', '=', 'DATE_SUB(period_end, INTERVAL 1 YEAR)'],
              ['prior.membership_type_id', '=', 'membership_type_id'],
              ['prior.counts_as_member', '=', TRUE],
            ],
          ],
          'orderBy' => ['membership_type_id:label' => 'ASC', 'fiscal_year' => 'DESC'],
        ],
      ],
      'match' => ['name'],
    ],
  ],
  [
    'name' => 'SavedSearch_Membership_YoY_SearchDisplay_Table',
    'entity' => 'SearchDisplay',
    'cleanup' => 'unused',
    'update' => 'always',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'Membership_YoY_Table',
        'label' => E::ts('Members Year-over-Year (by category)'),
        'saved_search_id.name' => 'Membership_YoY',
        'type' => 'table',
        'settings' => [
          'description' => NULL,
          'sort' => [['membership_type_id:label', 'ASC'], ['fiscal_year', 'DESC']],
          'limit' => 50,
          'pager' => [],
          'placeholder' => 5,
          'columns' => [
            ['type' => 'field', 'key' => 'fiscal_year', 'dataType' => 'Integer', 'label' => E::ts('Fiscal Year'), 'sortable' => TRUE],
            ['type' => 'field', 'key' => 'membership_type_id:label', 'dataType' => 'String', 'label' => E::ts('Category'), 'sortable' => TRUE],
            ['type' => 'field', 'key' => 'members', 'dataType' => 'Integer', 'label' => E::ts('Members'), 'sortable' => TRUE],
            ['type' => 'field', 'key' => 'prior.members', 'dataType' => 'Integer', 'label' => E::ts('Prior Year'), 'sortable' => TRUE],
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
