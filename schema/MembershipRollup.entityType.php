<?php
use CRM_Membershipanalytics_ExtensionUtil as E;

/**
 * Materialized per-period membership rollup — a reusable base for period-comparison reports.
 *
 * One row per period_end × membership_type_id × status_bucket with:
 *   members = COUNT(*)              — all memberships in that period/category/bucket
 *   counted = SUM(counts_as_member) — the counted-as-member subset
 *
 * This is the per-period aggregate that trend / year-over-year / month-over-month reports build on.
 * Computing it means scanning the whole snapshot, so it is materialized once per refresh (by
 * MembershipRollup.Rebuild) and the SearchKit reports self-join these few thousand indexed rows — to
 * the prior month or prior year — instead of re-aggregating the snapshot on every page query. On
 * MySQL 8 a plain SQL view would be re-aggregated once per self-join reference; this table is read,
 * not recomputed, so the comparison reports stay in the tens of milliseconds.
 */
return [
  'name' => 'MembershipRollup',
  'table' => 'civicrm_membership_rollup',
  'class' => 'CRM_Membershipanalytics_DAO_MembershipRollup',
  'getInfo' => fn() => [
    'title' => E::ts('Membership Rollup'),
    'title_plural' => E::ts('Membership Rollups'),
    'description' => E::ts('Per-period counted/total members by category and status bucket (reusable period-comparison base).'),
    'log' => TRUE,
  ],
  'getFields' => fn() => [
    'id' => [
      'title' => E::ts('ID'),
      'sql_type' => 'int unsigned',
      'input_type' => 'Number',
      'required' => TRUE,
      'description' => E::ts('Unique MembershipRollup ID'),
      'primary_key' => TRUE,
      'auto_increment' => TRUE,
    ],
    'period_end' => [
      'title' => E::ts('Period End'),
      'sql_type' => 'date',
      'input_type' => 'Select Date',
      'description' => E::ts('Last day of the period; the as-of instant'),
    ],
    'fiscal_year' => [
      'title' => E::ts('Fiscal Year'),
      'sql_type' => 'int',
      'input_type' => 'Number',
      'description' => E::ts('Fiscal year containing period_end'),
    ],
    'calendar_year' => [
      'title' => E::ts('Calendar Year'),
      'sql_type' => 'int',
      'input_type' => 'Number',
      'description' => E::ts('Calendar year containing period_end'),
    ],
    'membership_type_id' => [
      'title' => E::ts('Membership Type'),
      'sql_type' => 'int unsigned',
      'input_type' => 'Select',
      'description' => E::ts('Category as of the period'),
      'pseudoconstant' => [
        'table' => 'civicrm_membership_type',
        'key_column' => 'id',
        'label_column' => 'name',
      ],
    ],
    'status_bucket' => [
      'title' => E::ts('Status Bucket'),
      'sql_type' => 'int unsigned',
      'input_type' => 'Select',
      'description' => E::ts('Classified lifecycle bucket (new/current/grace/pending/dropped/archived/cancelled/deceased/lapsed)'),
      'pseudoconstant' => [
        'option_group_name' => 'membership_status_bucket',
      ],
    ],
    'members' => [
      'title' => E::ts('Members (all statuses)'),
      'sql_type' => 'int',
      'input_type' => 'Number',
      'description' => E::ts('All memberships in the period/category/bucket'),
    ],
    'counted' => [
      'title' => E::ts('Counted Members'),
      'sql_type' => 'int',
      'input_type' => 'Number',
      'description' => E::ts('Counted-as-member subset'),
    ],
  ],
  'getIndices' => fn() => [
    // Natural grain — one row per period/category/bucket.
    'unique_period_type_bucket' => [
      'fields' => ['period_end' => TRUE, 'membership_type_id' => TRUE, 'status_bucket' => TRUE],
      'unique' => TRUE,
    ],
    // Covers the self-join lookup key (prior-month / prior-year arms match on type + bucket, then
    // the shifted period_end).
    'index_join' => [
      'fields' => ['membership_type_id' => TRUE, 'status_bucket' => TRUE, 'period_end' => TRUE],
      'unique' => FALSE,
    ],
  ],
  'getPaths' => fn() => [],
];
