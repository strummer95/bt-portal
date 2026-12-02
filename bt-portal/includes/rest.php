<?php
/**
 * BT Portal — REST API endpoints (boomerts/v1 portal routes).
 * Ported from BT-Sched-2-API. Callback functions carry the btp_ prefix so the
 * plugin can run alongside the old snippet without redeclare fatals; routes,
 * params, and behavior are identical.
 */
if (!defined('ABSPATH')) exit;

add_action( 'rest_api_init', function() {
    $ns = 'boomerts/v1';

    // ── JOBS ─────────────────────────────────────────────────────────────
    register_rest_route( $ns, '/jobs', ['methods'=>'GET','callback'=>'btp_get_jobs','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/jobs', ['methods'=>'POST','callback'=>'btp_create_job','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/jobs/(?P<id>\d+)', ['methods'=>'PUT','callback'=>'btp_update_job','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/jobs/(?P<id>\d+)', ['methods'=>'DELETE','callback'=>'btp_delete_job','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/jobs/(?P<id>\d+)/status', ['methods'=>'POST','callback'=>'btp_update_job_status','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/jobs/reorder', ['methods'=>'POST','callback'=>'btp_reorder_jobs','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/jobs/sort', ['methods'=>'POST','callback'=>'btp_sort_jobs','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/jobs/blank-history', ['methods'=>'GET','callback'=>'btp_blank_history','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/jobs/dtf-match', ['methods'=>'GET','callback'=>'btp_dtf_match','permission_callback'=>'btp_rest_can_access']);

    // ── STORES ───────────────────────────────────────────────────────────
    register_rest_route( $ns, '/stores', ['methods'=>'GET','callback'=>'btp_get_stores','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/stores', ['methods'=>'POST','callback'=>'btp_create_store','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/stores/(?P<id>\d+)', ['methods'=>'PUT','callback'=>'btp_update_store','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/stores/(?P<id>\d+)', ['methods'=>'DELETE','callback'=>'btp_delete_store','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/stores/reorder', ['methods'=>'POST','callback'=>'btp_reorder_stores','permission_callback'=>'btp_rest_can_access']);

    // ── STORE CATEGORIES ─────────────────────────────────────────────────
    register_rest_route( $ns, '/store-categories', ['methods'=>'GET','callback'=>'btp_get_store_cats','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/store-categories', ['methods'=>'POST','callback'=>'btp_create_store_cat','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/store-categories/(?P<id>\d+)', ['methods'=>'PUT','callback'=>'btp_update_store_cat','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/store-categories/(?P<id>\d+)', ['methods'=>'DELETE','callback'=>'btp_delete_store_cat','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/store-categories/reorder', ['methods'=>'POST','callback'=>'btp_reorder_store_cats','permission_callback'=>'btp_rest_can_access']);

    // ── BACKUPS ───────────────────────────────────────────────────────────
    register_rest_route( $ns, '/backups', ['methods'=>'GET','callback'=>'btp_get_backups','permission_callback'=>'btp_rest_can_backup']);
    register_rest_route( $ns, '/backups', ['methods'=>'POST','callback'=>'btp_create_backup','permission_callback'=>'btp_rest_can_backup']);
    register_rest_route( $ns, '/backups/(?P<id>\d+)', ['methods'=>'GET','callback'=>'btp_get_backup','permission_callback'=>'btp_rest_can_backup']);
    register_rest_route( $ns, '/backups/(?P<id>\d+)', ['methods'=>'DELETE','callback'=>'btp_delete_backup','permission_callback'=>'btp_rest_can_backup']);
    register_rest_route( $ns, '/backups/(?P<id>\d+)/restore', ['methods'=>'POST','callback'=>'btp_restore_backup','permission_callback'=>'btp_rest_can_backup']);

    // ── CONTACTS ──────────────────────────────────────────────────────────
    register_rest_route( $ns, '/contacts', ['methods'=>'GET','callback'=>'btp_get_contacts','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/contacts', ['methods'=>'POST','callback'=>'btp_create_contact','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/contacts/(?P<id>\d+)', ['methods'=>'DELETE','callback'=>'btp_delete_contact','permission_callback'=>'btp_rest_can_access']);

    // ── DAY NOTES (shared across all employees) ──────────────────────────
    register_rest_route( $ns, '/day-notes', ['methods'=>'GET','callback'=>'btp_get_day_notes','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/day-notes', ['methods'=>'POST','callback'=>'btp_save_day_note','permission_callback'=>'btp_rest_can_access']);

    // ── CLOSED DAYS (shared day capacity / closures) ─────────────────────
    register_rest_route( $ns, '/closed-days', ['methods'=>'GET','callback'=>'btp_get_closed_days','permission_callback'=>'btp_rest_can_access']);
    register_rest_route( $ns, '/closed-days', ['methods'=>'POST','callback'=>'btp_save_closed_day','permission_callback'=>'btp_rest_can_access']);
});

// ── JOB CALLBACKS ────────────────────────────────────────────────────────
function btp_get_jobs( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_jobs';
    $week_start = $request->get_param('week_start');
    if ( $week_start ) {
        $week_end_param = $request->get_param('week_end');
        $week_end = $week_end_param
            ? sanitize_text_field($week_end_param)
            : date('Y-m-d', strtotime($week_start.' +6 days'));
        $jobs = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE due_date BETWEEN %s AND %s ORDER BY due_date ASC, sort_order ASC, id ASC",$week_start,$week_end));
    } else {
        $jobs = $wpdb->get_results("SELECT * FROM $table ORDER BY due_date ASC, sort_order ASC, id ASC");
    }
    return rest_ensure_response($jobs);
}

/**
 * DTF Studio cards already on the board under an order number (0.55.5).
 *
 * The New Job window asks before saving, so a gang sheet order that carded
 * itself doesn't get a second, hand-typed card. Only auto_kind 'dtf' cards
 * count: Printavo jobs go on several days on purpose and must save silently.
 * Reads the whole table, not the loaded week, since the DTF card can sit on
 * another week from the one on screen.
 */
function btp_dtf_match( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_jobs';
    $num = ltrim( trim( sanitize_text_field( (string) $request->get_param('order_num') ) ), '#' );
    if ( $num === '' ) return rest_ensure_response([]);
    $cols = $wpdb->get_col("SHOW COLUMNS FROM $table", 0);
    if ( ! is_array($cols) || ! in_array('auto_kind', $cols, true) ) return rest_ensure_response([]);
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, order_num, customer, due_date FROM $table WHERE auto_kind=%s AND (order_num=%s OR order_num=%s) ORDER BY due_date ASC LIMIT 5",
        'dtf', $num, '#'.$num
    ) );
    return rest_ensure_response( $rows ?: [] );
}

/**
 * A card needs a real due date (0.56.1). due_date is a NOT NULL date column, so
 * a blank one is stored as 0000-00-00: the card lands on no week of the board,
 * nobody can see it, and it only ever shows up as a blank line in the
 * previous-weeks count. Refuse it instead.
 */
/**
 * The job's line items, as JSON, or '' when there is nothing usable.
 *
 * Only qty, location and garment are kept, each coerced to a short string:
 * this is written straight back out to the browser, so nothing else a caller
 * sends is stored. An unparseable or empty value returns '' and the reader
 * falls back to the old packed-location behaviour.
 */
/* The columns the jobs table actually has, once per request.
   A write that names a column the table does not have fails whole, and
   $wpdb->insert reports only false, so one missing column takes down saving
   every job rather than losing one field. That is exactly what 0.60.1 did
   with line_items. btp_jobs_fields() drops anything the table cannot take, so
   a site whose migration has not run yet still saves the job and simply does
   not carry the new field. The DTF card insert in dtf-jobs.php has filtered
   itself this way since 0.55.0; this is the same guard on the main path. */
function btp_jobs_cols() {
    static $cols = null;
    if ( $cols !== null ) return $cols;
    global $wpdb;
    $got = $wpdb->get_col("SHOW COLUMNS FROM {$wpdb->prefix}bt_jobs", 0);
    $cols = is_array($got) ? $got : [];
    return $cols;
}

function btp_jobs_fields($fields) {
    $cols = btp_jobs_cols();
    if ( ! $cols ) return $fields;          // could not read the table: change nothing
    return array_intersect_key($fields, array_flip($cols));
}

function btp_sanitize_line_items($raw) {
    if (!is_string($raw) || $raw === '') return '';
    $a = json_decode($raw, true);
    if (!is_array($a) || !$a) return '';
    $out = array();
    foreach ($a as $li) {
        if (!is_array($li)) continue;
        $row = array(
            'qty'      => substr(sanitize_text_field((string) ($li['qty'] ?? '')), 0, 12),
            'location' => substr(sanitize_text_field((string) ($li['location'] ?? '')), 0, 60),
            'garment'  => substr(sanitize_text_field((string) ($li['garment'] ?? '')), 0, 60),
        );
        if ($row['qty'] === '' && $row['location'] === '' && $row['garment'] === '') continue;
        $out[] = $row;
        if (count($out) >= 50) break;
    }
    return $out ? wp_json_encode($out) : '';
}

function btp_valid_due_date( $d ) {
    $d = (string) $d;
    if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m ) ) return false;
    return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
}

/**
 * Remember who sent a job save with no due date (0.56.2). Every blank card on
 * the board came from one of these: before 0.56.1 an empty POST /jobs made a
 * new blank card, and an empty full PUT wiped a real one blank, from anywhere,
 * no login needed. They are refused now; this keeps the last 50 so the
 * previous-weeks list can show what is still trying.
 */
function btp_note_rejected_job_write( $request ) {
    $log = get_option('btp_rejected_job_writes', []);
    if ( ! is_array($log) ) $log = [];
    $u = wp_get_current_user();
    array_unshift($log, [
        'at'     => current_time('mysql', true),
        'method' => $request->get_method(),
        'route'  => $request->get_route(),
        'ip'     => sanitize_text_field( $_SERVER['REMOTE_ADDR'] ?? '' ),
        'agent'  => substr( sanitize_text_field( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 0, 200 ),
        'ref'    => substr( esc_url_raw( $_SERVER['HTTP_REFERER'] ?? '' ), 0, 200 ),
        'user'   => ( $u && $u->ID ) ? $u->user_login : '',
    ]);
    update_option('btp_rejected_job_writes', array_slice($log, 0, 50), false);
}

/**
 * What each no-date card used to be (0.56.2), from the backups. A card born
 * blank is junk; one that was wiped blank by an empty edit still has its old
 * contents in an earlier nightly backup. Only backups taken since the last
 * restore are read, because a restore gives every card a new id.
 */
function btp_blank_history( $request ) {
    global $wpdb; $jobs = $wpdb->prefix.'bt_jobs'; $bk = $wpdb->prefix.'bt_backups';
    $blank = $wpdb->get_results("SELECT * FROM $jobs WHERE due_date < '1000-01-01' OR due_date IS NULL ORDER BY id ASC", ARRAY_A);
    $out = ['cards' => [], 'backups_read' => 0, 'oldest_backup' => '', 'rejected' => get_option('btp_rejected_job_writes', [])];
    if ( ! $blank ) return rest_ensure_response($out);

    $since = $wpdb->get_var("SELECT MAX(created_at) FROM $bk WHERE type='pre_restore'");
    $rows  = $since
        ? $wpdb->get_results($wpdb->prepare("SELECT id, label, created_at FROM $bk WHERE created_at > %s ORDER BY created_at DESC", $since))
        : $wpdb->get_results("SELECT id, label, created_at FROM $bk ORDER BY created_at DESC");

    $want = [];
    foreach ($blank as $b) $want[(int) $b['id']] = null;
    $seen = [];
    foreach ( (array) $rows as $r ) {
        $snap = json_decode( (string) $wpdb->get_var($wpdb->prepare("SELECT snapshot FROM $bk WHERE id=%d", $r->id)), true );
        if ( ! is_array($snap) ) continue;
        $out['backups_read']++;
        $out['oldest_backup'] = $r->label;
        foreach ( $snap['jobs'] ?? [] as $j ) {
            $id = (int) ($j['id'] ?? 0);
            if ( ! array_key_exists($id, $want) ) continue;
            $seen[$id] = true;
            if ( $want[$id] !== null ) continue;   // newest real version already found
            $real = trim((string)($j['order_num'] ?? '')) !== '' || trim((string)($j['customer'] ?? '')) !== ''
                 || btp_valid_due_date($j['due_date'] ?? '');
            if ( $real ) {
                $want[$id] = [
                    'backup' => $r->label,
                    'job'    => array_intersect_key($j, array_flip(['order_num','customer','qty','location','dept','status','due_date','art_link','notes','garment_type','line_items','caution'])),
                ];
            }
        }
        unset($snap);
    }
    foreach ($blank as $b) {
        $id = (int) $b['id'];
        $out['cards'][] = [
            'id'         => $id,
            'created_at' => $b['created_at'] ?? '',
            'updated_at' => $b['updated_at'] ?? '',
            'in_backups' => !empty($seen[$id]),
            'was'        => $want[$id],
        ];
    }
    return rest_ensure_response($out);
}

function btp_create_job( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_jobs';
    $p = $request->get_json_params();
    if ( ! btp_valid_due_date( $p['due_date'] ?? '' ) ) { btp_note_rejected_job_write($request); return new WP_Error('no_due_date','A job needs a due date.',['status'=>400]); }
    $result = $wpdb->insert($table, btp_jobs_fields([
        'order_num'    => sanitize_text_field($p['order_num']??''),
        'customer'     => sanitize_text_field($p['customer']??''),
        'qty'          => intval($p['qty']??0),
        'location'     => sanitize_text_field($p['location']??''),
        'dept'         => sanitize_text_field($p['dept']??''),
        'status'       => sanitize_text_field($p['status']??'None'),
        'due_date'     => sanitize_text_field($p['due_date']??''),
        'art_link'     => sanitize_text_field($p['art_link']??''),
        'notes'        => sanitize_textarea_field($p['notes']??''),
        'garment_type' => sanitize_text_field($p['garment_type']??''),
        'line_items'   => btp_sanitize_line_items($p['line_items'] ?? ''),
        'caution'      => intval($p['caution']??0),
        'created_by'   => sanitize_text_field($p['user_name']??''),
    ]));

    if ($result===false) return new WP_Error('db_error','Could not create job',['status'=>500]);
    return rest_ensure_response($wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$wpdb->insert_id)));
}

function btp_update_job( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_jobs'; $id = intval($request['id']);
    $p = $request->get_json_params();
    if ( !empty($p['_partial']) ) {
        $fields = [];
        if ( array_key_exists('caution',     $p) ) $fields['caution']     = intval($p['caution']);
        if ( array_key_exists('status',      $p) ) $fields['status']      = sanitize_text_field($p['status']);
        if ( array_key_exists('sort_order',  $p) ) $fields['sort_order']  = intval($p['sort_order']);
        if ( array_key_exists('dept',        $p) ) $fields['dept']        = sanitize_text_field($p['dept']);
        if ( array_key_exists('notes',       $p) ) $fields['notes']       = sanitize_textarea_field($p['notes']);
        if ( !empty($fields) ) $wpdb->update($table, $fields, ['id'=>$id]);
        return rest_ensure_response($wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$id)));
    }
    if ( ! btp_valid_due_date( $p['due_date'] ?? '' ) ) { btp_note_rejected_job_write($request); return new WP_Error('no_due_date','A job needs a due date.',['status'=>400]); }
    $result = $wpdb->update($table, btp_jobs_fields([
        'order_num'    => sanitize_text_field($p['order_num']??''),
        'customer'     => sanitize_text_field($p['customer']??''),
        'qty'          => intval($p['qty']??0),
        'location'     => sanitize_text_field($p['location']??''),
        'dept'         => sanitize_text_field($p['dept']??''),
        'status'       => sanitize_text_field($p['status']??'None'),
        'due_date'     => sanitize_text_field($p['due_date']??''),
        'art_link'     => sanitize_text_field($p['art_link']??''),
        'notes'        => sanitize_textarea_field($p['notes']??''),
        'garment_type' => sanitize_text_field($p['garment_type']??''),
        'line_items'   => btp_sanitize_line_items($p['line_items'] ?? ''),
        'caution'      => intval($p['caution']??0),
    ]),['id'=>$id]);
    if ( $result === false ) return new WP_Error('db_error','Could not update job',['status'=>500]);
    return rest_ensure_response($wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$id)));
}

function btp_delete_job( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_jobs'; $id = intval($request['id']);
    $wpdb->delete($table,['id'=>$id]);
    return rest_ensure_response(['deleted'=>true,'id'=>$id]);
}

function btp_update_job_status( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_jobs'; $id = intval($request['id']);
    $p = $request->get_json_params();
    $wpdb->update($table,['status'=>sanitize_text_field($p['status']??'None')],['id'=>$id]);
    return rest_ensure_response($wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$id)));
}

function btp_reorder_jobs( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_jobs';
    $items = $request->get_json_params()['items'] ?? [];
    foreach ($items as $item) {
        $wpdb->update($table,['sort_order'=>intval($item['sort_order']??0)],['id'=>intval($item['id'])]);
    }
    return rest_ensure_response(['ok'=>true]);
}

// Accepts {order:[id1,id2,...]} — called by drag-to-reorder in the frontend
function btp_sort_jobs( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_jobs';
    $order = $request->get_json_params()['order'] ?? [];
    if ( empty($order) || !is_array($order) ) {
        return new WP_Error('bad_request','Invalid order',['status'=>400]);
    }
    foreach ( $order as $i => $id ) {
        $wpdb->update($table,['sort_order' => $i + 1],['id' => intval($id)]);
    }
    return rest_ensure_response(['saved'=>true]);
}

// ── STORE CALLBACKS ───────────────────────────────────────────────────────
function btp_get_stores( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_stores';
    $stores = $wpdb->get_results("SELECT * FROM $table ORDER BY sort_order ASC, name ASC");
    return rest_ensure_response($stores);
}

function btp_create_store( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_stores';
    $p = $request->get_json_params();
    $row_data = [
        'name'           => sanitize_text_field($p['name']??''),
        'store_code'     => sanitize_text_field($p['store_code']??''),
        'open_date'      => sanitize_text_field($p['open_date']??'') ?: null,
        'close_date'     => sanitize_text_field($p['close_date']??'') ?: null,
        'fulfillment'    => sanitize_text_field($p['fulfillment']??''),
        'status'         => sanitize_text_field($p['status']??'Upcoming'),
        'link'           => sanitize_text_field($p['link']??''),
        'contact_name'   => sanitize_text_field($p['contact_name']??''),
        'contact_email'  => sanitize_email($p['contact_email']??''),
        'notes'          => sanitize_textarea_field($p['notes']??''),
        'category_id'    => !empty($p['category_id']) ? intval($p['category_id']) : null,
        'sort_order'     => intval($p['sort_order']??0),
        'delivery_dates' => sanitize_text_field($p['delivery_dates']??'[]'),
    ];
    // Only written once the migration has added the column, so a site where
    // the ALTER has not run yet still saves stores normally.
    if ( function_exists('btp_ss_opts_col') && btp_ss_opts_col() ) {
        $row_data['schedule_opts'] = btp_sanitize_schedule_opts($p['schedule_opts']??null);
    }
    $result = $wpdb->insert($table, $row_data);
    if ($result===false) return new WP_Error('db_error','Could not create store',['status'=>500]);
    $new_id = $wpdb->insert_id;
    if ( function_exists('btp_store_schedule_sync') ) btp_store_schedule_sync($new_id);
    return rest_ensure_response($wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$new_id)));
}

function btp_update_store( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_stores'; $id = intval($request['id']);
    $p = $request->get_json_params();
    $row_data = [
        'name'           => sanitize_text_field($p['name']??''),
        'store_code'     => sanitize_text_field($p['store_code']??''),
        'open_date'      => sanitize_text_field($p['open_date']??'') ?: null,
        'close_date'     => sanitize_text_field($p['close_date']??'') ?: null,
        'fulfillment'    => sanitize_text_field($p['fulfillment']??''),
        'status'         => sanitize_text_field($p['status']??'Upcoming'),
        'link'           => sanitize_text_field($p['link']??''),
        'contact_name'   => sanitize_text_field($p['contact_name']??''),
        'contact_email'  => sanitize_email($p['contact_email']??''),
        'notes'          => sanitize_textarea_field($p['notes']??''),
        'category_id'    => !empty($p['category_id']) ? intval($p['category_id']) : null,
        'sort_order'     => intval($p['sort_order']??0),
        'delivery_dates' => sanitize_text_field($p['delivery_dates']??'[]'),
    ];
    if ( function_exists('btp_ss_opts_col') && btp_ss_opts_col() ) {
        $row_data['schedule_opts'] = btp_sanitize_schedule_opts($p['schedule_opts']??null);
    }
    $wpdb->update($table, $row_data, ['id'=>$id]);
    if ( function_exists('btp_store_schedule_sync') ) btp_store_schedule_sync($id);
    return rest_ensure_response($wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$id)));
}

function btp_delete_store( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_stores'; $id = intval($request['id']);
    if ( function_exists('btp_store_schedule_purge') ) btp_store_schedule_purge($id);
    $wpdb->delete($table,['id'=>$id]);
    return rest_ensure_response(['deleted'=>true,'id'=>$id]);
}

/**
 * Normalise the three schedule checkboxes into stored JSON. A store saved
 * before this existed sends nothing, and keeps whatever it already had
 * (NULL, meaning no cards) rather than being switched off explicitly.
 */
function btp_sanitize_schedule_opts( $raw ) {
    if ( $raw === null || $raw === '' ) return null;
    $o = is_array($raw) ? $raw : json_decode((string) $raw, true);
    if ( ! is_array($o) ) return null;
    return wp_json_encode([
        'open'   => ! empty($o['open']),
        'cutoff' => ! empty($o['cutoff']),
        'ship'   => ! empty($o['ship']),
    ]);
}

function btp_reorder_stores( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_stores';
    $items = $request->get_json_params()['items'] ?? [];
    foreach ($items as $item) {
        $wpdb->update($table,[
            'sort_order'  => intval($item['sort_order']??0),
            'category_id' => !empty($item['category_id']) ? intval($item['category_id']) : null,
        ],['id'=>intval($item['id'])]);
    }
    return rest_ensure_response(['ok'=>true]);
}

// ── STORE CATEGORY CALLBACKS ──────────────────────────────────────────────
function btp_get_store_cats( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_store_categories';
    return rest_ensure_response($wpdb->get_results("SELECT * FROM $table ORDER BY sort_order ASC, id ASC"));
}

function btp_create_store_cat( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_store_categories';
    $p = $request->get_json_params();
    $maxOrder = $wpdb->get_var("SELECT MAX(sort_order) FROM $table") ?? 0;
    $wpdb->insert($table,[
        'name'       => sanitize_text_field($p['name']??'New Category'),
        'sort_order' => intval($maxOrder)+1,
    ]);
    return rest_ensure_response($wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$wpdb->insert_id)));
}

function btp_update_store_cat( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_store_categories'; $id = intval($request['id']);
    $p = $request->get_json_params();
    $wpdb->update($table,['name'=>sanitize_text_field($p['name']??'')],['id'=>$id]);
    return rest_ensure_response($wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$id)));
}

function btp_delete_store_cat( $request ) {
    global $wpdb;
    $table  = $wpdb->prefix.'bt_store_categories';
    $stores = $wpdb->prefix.'bt_stores';
    $id     = intval($request['id']);
    $wpdb->update($stores,['category_id'=>null],['category_id'=>$id]);
    $wpdb->delete($table,['id'=>$id]);
    return rest_ensure_response(['deleted'=>true,'id'=>$id]);
}

function btp_reorder_store_cats( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_store_categories';
    $items = $request->get_json_params()['items'] ?? [];
    foreach ($items as $item) {
        $wpdb->update($table,['sort_order'=>intval($item['sort_order']??0)],['id'=>intval($item['id'])]);
    }
    return rest_ensure_response(['ok'=>true]);
}

// ── BACKUP CALLBACKS ──────────────────────────────────────────────────────
function btp_get_backups( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_backups';
    return rest_ensure_response($wpdb->get_results("SELECT id,label,type,created_at FROM $table ORDER BY created_at DESC LIMIT 20"));
}

function btp_create_backup( $request ) {
    global $wpdb;
    $wpdb->suppress_errors(true);
    $table  = $wpdb->prefix.'bt_backups';
    $jobs   = $wpdb->prefix.'bt_jobs';
    $stores = $wpdb->prefix.'bt_stores';
    $p      = $request->get_json_params();
    $label  = sanitize_text_field($p['label'] ?? ('Manual — ' . date('M j, Y g:i a')));
    $type   = sanitize_text_field($p['type']  ?? 'manual');
    $cols = $wpdb->get_col("SHOW COLUMNS FROM $table", 0);
    if (!in_array('type', $cols)) {
        $wpdb->query("ALTER TABLE $table ADD COLUMN type varchar(50) DEFAULT 'manual' AFTER label");
    }
    $data = wp_json_encode([
        'jobs'   => $wpdb->get_results("SELECT * FROM $jobs",   ARRAY_A) ?: [],
        'stores' => $wpdb->get_results("SELECT * FROM $stores", ARRAY_A) ?: [],
    ]);
    $result = $wpdb->insert($table, ['label' => $label, 'type' => $type, 'snapshot' => $data]);
    if ($result === false) {
        $wpdb->suppress_errors(false);
        return new WP_Error('db_error', 'Could not create backup: ' . $wpdb->last_error, ['status' => 500]);
    }
    $new_id = $wpdb->insert_id;
    $keep_ids = $wpdb->get_col("SELECT id FROM $table ORDER BY created_at DESC LIMIT 30");
    if (!empty($keep_ids)) {
        $id_list = implode(',', array_map('intval', $keep_ids));
        $wpdb->query("DELETE FROM $table WHERE id NOT IN ($id_list)");
    }
    $wpdb->suppress_errors(false);
    return rest_ensure_response(['id' => $new_id, 'label' => $label, 'type' => $type]);
}

function btp_get_backup( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_backups'; $id = intval($request['id']);
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$id));
    if (!$row) return new WP_Error('not_found','Backup not found',['status'=>404]);
    $row->snapshot = json_decode($row->snapshot, true);
    return rest_ensure_response($row);
}

function btp_delete_backup( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_backups'; $id = intval($request['id']);
    $wpdb->delete($table,['id'=>$id]);
    return rest_ensure_response(['deleted'=>true,'id'=>$id]);
}

function btp_restore_backup( $request ) {
    global $wpdb;
    $table  = $wpdb->prefix.'bt_backups';
    $jobs   = $wpdb->prefix.'bt_jobs';
    $stores = $wpdb->prefix.'bt_stores';
    $id     = intval($request['id']);
    $row    = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d", $id));
    if (!$row) return new WP_Error('not_found','Backup not found',['status'=>404]);
    $snap = json_decode($row->snapshot, true);
    if (!$snap) return new WP_Error('bad_data','Backup data corrupt',['status'=>500]);
    $pre = wp_json_encode([
        'jobs'   => $wpdb->get_results("SELECT * FROM $jobs",   ARRAY_A),
        'stores' => $wpdb->get_results("SELECT * FROM $stores", ARRAY_A),
    ]);
    $wpdb->insert($table, ['label'=>'Pre-restore — '.date('M j, Y g:i a'), 'type'=>'pre_restore', 'snapshot'=>$pre]);
    // Stores are reinserted with fresh ids, so any store_id stamped on a job
    // by the schedule sync would point at the wrong store (or nothing) after a
    // restore. Rebuild the map as we go and rewrite the jobs to match.
    $wpdb->query("TRUNCATE TABLE $stores");
    $store_map = [];
    foreach ($snap['stores'] ?? [] as $store) {
        $old_store_id = isset($store['id']) ? intval($store['id']) : 0;
        unset($store['id']);
        $wpdb->insert($stores, $store);
        if ($old_store_id) $store_map[$old_store_id] = $wpdb->insert_id;
    }

    $wpdb->query("TRUNCATE TABLE $jobs");
    foreach ($snap['jobs'] ?? [] as $job) {
        unset($job['id']);
        if ( ! empty($job['store_id']) ) {
            $old_ref = intval($job['store_id']);
            $job['store_id'] = $store_map[$old_ref] ?? null;
            if ( $job['store_id'] === null ) $job['auto_kind'] = '';
        }
        $wpdb->insert($jobs, $job);
    }

    if ( function_exists('btp_store_schedule_sync_all') ) btp_store_schedule_sync_all();

    return rest_ensure_response(['restored'=>true, 'label'=>$row->label]);
}

// ── CONTACT CALLBACKS ─────────────────────────────────────────────────────
function btp_get_contacts( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_contacts';
    return rest_ensure_response($wpdb->get_results("SELECT * FROM $table ORDER BY created_at DESC"));
}
function btp_create_contact( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_contacts';
    $p = $request->get_json_params();
    $result = $wpdb->insert($table,[
        'first_name' => sanitize_text_field($p['first_name']??''),
        'last_name'  => sanitize_text_field($p['last_name']??''),
        'school_org' => sanitize_text_field($p['school_org']??''),
        'city_state' => sanitize_text_field($p['city_state']??''),
        'email'      => sanitize_email($p['email']??''),
        'phone'      => sanitize_text_field($p['phone']??''),
        'message'    => sanitize_textarea_field($p['message']??''),
        'source'     => sanitize_text_field($p['source']??'website_form'),
    ]);
    if ($result===false) return new WP_Error('db_error','Could not save contact',['status'=>500]);
    return rest_ensure_response($wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$wpdb->insert_id)));
}
function btp_delete_contact( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_contacts'; $id = intval($request['id']);
    $wpdb->delete($table,['id'=>$id]);
    return rest_ensure_response(['deleted'=>true,'id'=>$id]);
}

// ── DAY NOTE CALLBACKS (shared across all employees) ──────────────────────
function btp_get_day_notes( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_day_notes';
    $start = $request->get_param('start');
    $end   = $request->get_param('end');
    if ( $start && $end ) {
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT note_date, note FROM $table WHERE note_date BETWEEN %s AND %s",
            sanitize_text_field($start),
            sanitize_text_field($end)
        ));
    } else {
        $rows = $wpdb->get_results("SELECT note_date, note FROM $table");
    }
    $out = new stdClass();
    foreach ( $rows as $r ) {
        $out->{$r->note_date} = $r->note;
    }
    return rest_ensure_response($out);
}

function btp_save_day_note( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_day_notes';
    $p = $request->get_json_params();
    $date = sanitize_text_field($p['date'] ?? '');
    $note = isset($p['note']) ? sanitize_textarea_field($p['note']) : '';
    $user = sanitize_text_field($p['user_name'] ?? '');
    if ( ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ) {
        return new WP_Error('bad_request','Invalid date',['status'=>400]);
    }
    if ( $note === '' ) {
        $wpdb->delete($table, ['note_date' => $date]);
        return rest_ensure_response(['date'=>$date, 'note'=>'', 'deleted'=>true]);
    }
    // Upsert (REPLACE INTO works because note_date is the primary key)
    $wpdb->query($wpdb->prepare(
        "REPLACE INTO $table (note_date, note, updated_by) VALUES (%s, %s, %s)",
        $date, $note, $user
    ));
    return rest_ensure_response(['date'=>$date, 'note'=>$note, 'updated_by'=>$user]);
}

// ── CLOSED DAY CALLBACKS (shared across all employees) ────────────────────
function btp_get_closed_days( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_closed_days';
    $start = $request->get_param('start');
    $end   = $request->get_param('end');
    if ( $start && $end ) {
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT day_date, capacity, reason FROM $table WHERE day_date BETWEEN %s AND %s",
            sanitize_text_field($start),
            sanitize_text_field($end)
        ));
    } else {
        $rows = $wpdb->get_results("SELECT day_date, capacity, reason FROM $table");
    }
    $out = new stdClass();
    foreach ( $rows as $r ) {
        $out->{$r->day_date} = [
            'capacity' => intval($r->capacity),
            'reason'   => $r->reason,
        ];
    }
    return rest_ensure_response($out);
}

function btp_save_closed_day( $request ) {
    global $wpdb; $table = $wpdb->prefix.'bt_closed_days';
    $p = $request->get_json_params();
    $date = sanitize_text_field($p['date'] ?? '');
    $user = sanitize_text_field($p['user_name'] ?? '');
    if ( ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ) {
        return new WP_Error('bad_request','Invalid date',['status'=>400]);
    }
    $capacity = isset($p['capacity']) ? intval($p['capacity']) : 100;
    $reason   = isset($p['reason']) ? sanitize_textarea_field($p['reason']) : '';
    // capacity 100 = fully open = no override; remove the row
    if ( $capacity >= 100 ) {
        $wpdb->delete($table, ['day_date' => $date]);
        return rest_ensure_response(['date'=>$date, 'capacity'=>100, 'deleted'=>true]);
    }
    // Upsert (REPLACE INTO works because day_date is the primary key)
    $wpdb->query($wpdb->prepare(
        "REPLACE INTO $table (day_date, capacity, reason, updated_by) VALUES (%s, %d, %s, %s)",
        $date, $capacity, $reason, $user
    ));
    return rest_ensure_response(['date'=>$date, 'capacity'=>$capacity, 'reason'=>$reason, 'updated_by'=>$user]);
}
