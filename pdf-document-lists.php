<?php
/**
 * Plugin Name: Lista dokumentów PDF i powiadomienia
 * Description: Twórz listy dokumentów PDF, wyświetlaj je shortcode i wyszukiwarką AJAX oraz powiadamiaj subskrybentów o zmianach.
 * Version: 1.5.1
 * Author: Your Team
 * Text Domain: pdf-document-lists
 */

if (!defined('ABSPATH')) exit;

final class PDL_PDF_Document_Lists {
    const VERSION = '1.5.4';
    const DB_VERSION = '5';
    const NONCE_ACTION = 'pdl_frontend';

    public function __construct() {
        register_activation_hook(__FILE__, [$this, 'activate']);
        register_deactivation_hook(__FILE__, [__CLASS__, 'deactivate']);
        add_action('pdl_daily_integrity_scan', [$this, 'scan_document_integrity']);
        add_action('admin_init', [$this, 'maybe_upgrade']);
        add_action('admin_init', [$this, 'handle_admin_actions']);
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_enqueue_scripts', [$this, 'admin_assets']);
        add_shortcode('pdf_list', [$this, 'shortcode']);
        add_action('wp_enqueue_scripts', [$this, 'register_front_assets']);
        add_action('wp_ajax_pdl_search', [$this, 'ajax_search']);
        add_action('wp_ajax_nopriv_pdl_search', [$this, 'ajax_search']);
        add_action('wp_ajax_pdl_subscribe', [$this, 'ajax_subscribe']);
        add_action('wp_ajax_pdl_admin_search', [$this, 'ajax_admin_search']);
        add_action('wp_ajax_pdl_reorder_documents', [$this, 'ajax_reorder_documents']);
        add_action('wp_ajax_nopriv_pdl_subscribe', [$this, 'ajax_subscribe']);
        add_action('admin_post_pdl_verify', [$this, 'verify_subscription']);
        add_action('admin_post_nopriv_pdl_verify', [$this, 'verify_subscription']);
        add_action('admin_post_pdl_unsubscribe', [$this, 'unsubscribe']);
        add_action('admin_post_nopriv_pdl_unsubscribe', [$this, 'unsubscribe']);
        add_filter('wp_privacy_personal_data_exporters', [$this, 'register_privacy_exporter']);
        add_filter('wp_privacy_personal_data_erasers', [$this, 'register_privacy_eraser']);
    }

    private function table($name) {
        global $wpdb;
        return $wpdb->prefix . 'pdl_' . $name;
    }

    public function activate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $lists = $this->table('lists');
        $docs = $this->table('documents');
        $sections = $this->table('sections');
        $subs = $this->table('subscribers');
        $logs = $this->table('logs');
        dbDelta("CREATE TABLE $lists (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(190) NOT NULL,
            slug varchar(190) NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY slug (slug)
        ) $charset;");
        dbDelta("CREATE TABLE $sections (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            list_id bigint(20) unsigned NOT NULL,
            name varchar(190) NOT NULL,
            sort_order int(11) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY list_id (list_id)
        ) $charset;");
        dbDelta("CREATE TABLE $docs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            list_id bigint(20) unsigned NOT NULL,
            section_id bigint(20) unsigned NOT NULL DEFAULT 0,
            attachment_id bigint(20) unsigned NOT NULL,
            title varchar(255) NOT NULL,
            document_number varchar(190) NOT NULL DEFAULT '',
            description text NOT NULL,
            document_date date NULL,
            file_hash char(64) NOT NULL DEFAULT '',
            sort_order int(11) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY list_id (list_id),
            KEY attachment_id (attachment_id)
        ) $charset;");
        dbDelta("CREATE TABLE $subs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            list_id bigint(20) unsigned NOT NULL,
            email varchar(190) NOT NULL,
            verify_token char(64) NOT NULL DEFAULT '',
            unsubscribe_token char(64) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            created_at datetime NOT NULL,
            confirmed_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY list_email (list_id,email),
            KEY list_status (list_id,status)
        ) $charset;");
        dbDelta("CREATE TABLE $logs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            list_id bigint(20) unsigned NOT NULL,
            document_id bigint(20) unsigned NOT NULL DEFAULT 0,
            email varchar(190) NOT NULL,
            event_type varchar(40) NOT NULL,
            status varchar(20) NOT NULL,
            detail text NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY list_id (list_id),
            KEY created_at (created_at)
        ) $charset;");
        // Initialize stable manual document order for existing records.
        $existing_doc_ids = $wpdb->get_results("SELECT id, list_id FROM $docs ORDER BY list_id ASC, id ASC");
        $order_by_list = [];
        foreach ($existing_doc_ids as $existing_doc) {
            $doc_list_id = (int) $existing_doc->list_id;
            $order_by_list[$doc_list_id] = ($order_by_list[$doc_list_id] ?? 0) + 1;
            $wpdb->update($docs, ['sort_order' => $order_by_list[$doc_list_id]], ['id' => (int) $existing_doc->id], ['%d'], ['%d']);
        }

        // Subscriptions are global. Migrate legacy per-list records to list_id=0,
        // keeping a confirmed record in preference to pending/unsubscribed duplicates.
        $legacy_subscribers = $wpdb->get_results("SELECT * FROM $subs ORDER BY (status='confirmed') DESC, id ASC");
        $seen_emails = [];
        foreach ($legacy_subscribers as $subscriber) {
            $email_key = strtolower($subscriber->email);
            if (isset($seen_emails[$email_key])) {
                $wpdb->delete($subs, ['id' => (int) $subscriber->id]);
                continue;
            }
            $seen_emails[$email_key] = true;
            if ((int) $subscriber->list_id !== 0) {
                $wpdb->update($subs, ['list_id' => 0], ['id' => (int) $subscriber->id]);
            }
        }
        update_option('pdl_db_version', self::DB_VERSION);
        if (!wp_next_scheduled('pdl_daily_integrity_scan')) wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', 'pdl_daily_integrity_scan');
        if (!get_option('pdl_settings')) {
            add_option('pdl_settings', [
                'from_name' => get_bloginfo('name'),
                'from_email' => get_option('admin_email'),
                'subject' => '[{list}] Document library update',
                'message' => "Hello,\n\nThere has been an update to the PDF list \"{list}\".\n\n{changes}\n\nVisit {page_url} to view the documents.\n\n{unsubscribe}",
            ]);
        }
    }

    public function maybe_upgrade() {
        if (get_option('pdl_db_version') !== self::DB_VERSION) $this->activate();
    }

    public static function deactivate() {
        wp_clear_scheduled_hook('pdl_daily_integrity_scan');
    }

    public function admin_menu() {
        add_menu_page('Listy dokumentów PDF', 'Listy PDF', 'manage_options', 'pdl-lists', [$this, 'render_admin'], 'dashicons-media-document', 26);
        add_submenu_page('pdl-lists', 'Ustawienia e-mail', 'Ustawienia e-mail', 'manage_options', 'pdl-settings', [$this, 'render_settings']);
        add_submenu_page('pdl-lists', 'Global subscribers & Logs', 'Global subscribers & Logs', 'manage_options', 'pdl-subscribers', [$this, 'render_subscribers']);
    }

    public function admin_assets($hook) {
        if (strpos($hook, 'pdl-') === false) return;
        wp_enqueue_media();
        wp_enqueue_style('pdl-admin', plugin_dir_url(__FILE__) . 'assets/admin.css', [], self::VERSION);
        wp_enqueue_script('jquery-ui-sortable');
        wp_enqueue_script('pdl-admin', plugin_dir_url(__FILE__) . 'assets/admin.js', ['jquery', 'jquery-ui-sortable'], self::VERSION, true);
        wp_localize_script('pdl-admin', 'PDLAdmin', ['ajaxUrl'=>admin_url('admin-ajax.php'), 'nonce'=>wp_create_nonce('pdl_admin_search'), 'reorderNonce'=>wp_create_nonce('pdl_reorder_documents')]);
    }

    public function register_front_assets() {
        wp_register_style('pdl-front', plugin_dir_url(__FILE__) . 'assets/front.css', [], self::VERSION);
        wp_register_script('pdl-front', plugin_dir_url(__FILE__) . 'assets/front.js', ['jquery'], self::VERSION, true);
    }

    public function render_admin() {
        if (!current_user_can('manage_options')) return;
        global $wpdb;
        $lists_table = $this->table('lists');
        $docs_table = $this->table('documents');

        if (isset($_POST['pdl_create_list']) && check_admin_referer('pdl_create_list')) {
            $name = sanitize_text_field(wp_unslash($_POST['list_name'] ?? ''));
            if ($name !== '') {
                $slug = sanitize_title($name);
                $wpdb->insert($lists_table, ['name' => $name, 'slug' => $slug . '-' . wp_generate_password(5, false), 'created_at' => current_time('mysql')]);
                echo '<div class="notice notice-success is-dismissible"><p>List created.</p></div>';
            }
        }


        if (isset($_POST['pdl_update_list']) && check_admin_referer('pdl_update_list')) {
            $list_id = absint($_POST['list_id'] ?? 0);
            $name = sanitize_text_field(wp_unslash($_POST['list_name'] ?? ''));
            if ($list_id && $name !== '') {
                $wpdb->update($lists_table, ['name' => $name], ['id' => $list_id], ['%s'], ['%d']);
                echo '<div class="notice notice-success is-dismissible"><p>PDF list display name updated. The shortcode ID is unchanged.</p></div>';
            }
        }

        if (isset($_POST['pdl_update_section']) && check_admin_referer('pdl_update_section')) {
            $section_id = absint($_POST['section_id'] ?? 0);
            $list_id = absint($_POST['list_id'] ?? 0);
            $name = sanitize_text_field(wp_unslash($_POST['section_name'] ?? ''));
            if ($section_id && $list_id && $name !== '') {
                $wpdb->update($this->table('sections'), ['name' => $name], ['id' => $section_id, 'list_id' => $list_id], ['%s'], ['%d','%d']);
                echo '<div class="notice notice-success is-dismissible"><p>Section name updated.</p></div>';
            }
        }

        if (isset($_POST['pdl_add_section']) && check_admin_referer('pdl_add_section')) {
            $list_id = absint($_POST['list_id'] ?? 0);
            $section_name = sanitize_text_field(wp_unslash($_POST['section_name'] ?? ''));
            $valid_list = $wpdb->get_var($wpdb->prepare("SELECT id FROM $lists_table WHERE id=%d", $list_id));
            if ($valid_list && $section_name !== '') {
                $next_order = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(MAX(sort_order),0)+1 FROM {$this->table('sections')} WHERE list_id=%d", $list_id));
                $wpdb->insert($this->table('sections'), ['list_id'=>$list_id, 'name'=>$section_name, 'sort_order'=>$next_order, 'created_at'=>current_time('mysql')]);
                echo '<div class="notice notice-success is-dismissible"><p>Section added.</p></div>';
            }
        }

        if (isset($_POST['pdl_add_document']) && check_admin_referer('pdl_add_document')) {
            $list_id = absint($_POST['list_id'] ?? 0);
            $attachment_id = absint($_POST['attachment_id'] ?? 0);
            $title = sanitize_text_field(wp_unslash($_POST['doc_title'] ?? ''));
            $number = sanitize_text_field(wp_unslash($_POST['doc_number'] ?? ''));
            $description = sanitize_textarea_field(wp_unslash($_POST['doc_description'] ?? ''));
            $document_date = $this->sanitize_document_date($_POST['doc_date'] ?? '');
            $section_id = absint($_POST['section_id'] ?? 0);
            if ($section_id && !$wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->table('sections')} WHERE id=%d AND list_id=%d", $section_id, $list_id))) $section_id = 0;
            $path = get_attached_file($attachment_id);
            $mime = get_post_mime_type($attachment_id);
            if ($list_id && $attachment_id && $path && $mime === 'application/pdf' && file_exists($path)) {
                $hash = hash_file('sha256', $path);
                $next_doc_order = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(MAX(sort_order),0)+1 FROM $docs_table WHERE list_id=%d", $list_id));
                $wpdb->insert($docs_table, [
                    'list_id' => $list_id, 'section_id' => $section_id, 'attachment_id' => $attachment_id, 'sort_order' => $next_doc_order,
                    'title' => $title ?: $number ?: get_the_title($attachment_id),
                    'document_number' => $number, 'description' => $description, 'document_date' => $document_date,
                    'file_hash' => $hash, 'created_at' => current_time('mysql'), 'updated_at' => current_time('mysql')
                ]);
                $doc_id = (int) $wpdb->insert_id;
                $this->notify_list($list_id, 'A new PDF was added', $title ?: get_the_title($attachment_id), $doc_id, 'document_added');
                echo '<div class="notice notice-success is-dismissible"><p>PDF added. Confirmed subscribers have been notified.</p></div>';
            } else {
                echo '<div class="notice notice-error"><p>Please select a valid PDF from the Media Library and a list.</p></div>';
            }
        }

        if (isset($_POST['pdl_update_document']) && check_admin_referer('pdl_update_document')) {
            $doc_id = absint($_POST['doc_id'] ?? 0);
            $attachment_id = absint($_POST['attachment_id'] ?? 0);
            $title = sanitize_text_field(wp_unslash($_POST['doc_title'] ?? ''));
            $number = sanitize_text_field(wp_unslash($_POST['doc_number'] ?? ''));
            $description = sanitize_textarea_field(wp_unslash($_POST['doc_description'] ?? ''));
            $document_date = $this->sanitize_document_date($_POST['doc_date'] ?? '');
            $section_id = absint($_POST['section_id'] ?? 0);
            $old = $wpdb->get_row($wpdb->prepare("SELECT * FROM $docs_table WHERE id=%d", $doc_id));
            if ($old && $section_id && !$wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->table('sections')} WHERE id=%d AND list_id=%d", $section_id, (int)$old->list_id))) $section_id = 0;
            $path = get_attached_file($attachment_id);
            if ($old && $attachment_id && $path && get_post_mime_type($attachment_id) === 'application/pdf' && file_exists($path)) {
                $new_hash = hash_file('sha256', $path);
                $new_title = $title ?: $number ?: get_the_title($attachment_id);
                // Compare every subscriber-visible document field, not just the PDF bytes.
                $changed_fields = [];
                if ((int)$old->attachment_id !== $attachment_id || !hash_equals((string)$old->file_hash, (string)$new_hash)) $changed_fields[] = 'PDF file';
                if ((string)$old->title !== (string)$new_title) $changed_fields[] = 'name/title';
                if ((string)$old->document_number !== (string)$number) $changed_fields[] = 'document number';
                if ((string)$old->description !== (string)$description) $changed_fields[] = 'description';
                if ((string)($old->document_date ?? '') !== (string)$document_date) $changed_fields[] = 'date';
                if ((int)$old->section_id !== (int)$section_id) $changed_fields[] = 'section';

                $wpdb->update($docs_table, [
                    'attachment_id' => $attachment_id, 'section_id' => $section_id,
                    'title' => $new_title,
                    'document_number' => $number, 'description' => $description,
                    'document_date' => $document_date, 'file_hash' => $new_hash, 'updated_at' => current_time('mysql')
                ], ['id' => $doc_id]);

                if ($changed_fields) {
                    $change_summary = 'A PDF was updated (' . implode(', ', $changed_fields) . ')';
                    $this->notify_list((int)$old->list_id, $change_summary, $new_title, $doc_id, 'document_updated');
                }
                echo '<div class="notice notice-success is-dismissible"><p>Document updated.' . ($changed_fields ? ' Subscribers have been notified about: ' . esc_html(implode(', ', $changed_fields)) . '.' : ' No values changed, so no notification was sent.') . '</p></div>';
            }
        }

        if (isset($_GET['pdl_delete_doc']) && check_admin_referer('pdl_delete_doc_' . absint($_GET['pdl_delete_doc']))) {
            $wpdb->delete($docs_table, ['id' => absint($_GET['pdl_delete_doc'])]);
            echo '<div class="notice notice-success is-dismissible"><p>Document removed from this list.</p></div>';
        }

        if (isset($_GET['pdl_delete_list']) && check_admin_referer('pdl_delete_list_' . absint($_GET['pdl_delete_list']))) {
            $id = absint($_GET['pdl_delete_list']);
            $wpdb->delete($docs_table, ['list_id' => $id]);
            $wpdb->delete($this->table('sections'), ['list_id' => $id]);
            $wpdb->delete($lists_table, ['id' => $id]);
            echo '<div class="notice notice-success is-dismissible"><p>List, its sections and documents were deleted. Global subscribers were kept.</p></div>';
        }

        $lists = $wpdb->get_results("SELECT * FROM $lists_table ORDER BY name ASC");
        $active_id = isset($_GET['list']) ? absint($_GET['list']) : (int)($lists[0]->id ?? 0);
        echo '<div class="wrap pdl-admin-wrap" data-open-doc="' . absint($_GET['pdl_edit_doc'] ?? 0) . '">';
        echo '<div class="pdl-page-heading"><div><span class="pdl-eyebrow">DOCUMENT LIBRARY</span><h1>PDF lists</h1><p>Manage your document collections in one place.</p></div><div class="pdl-create-list"><form method="post">';
        wp_nonce_field('pdl_create_list');
        echo '<input type="text" name="list_name" required placeholder="New list name" aria-label="New list name">';
        submit_button('Create list', 'primary', 'pdl_create_list', false);
        echo '</form></div></div>';
        echo '<div class="pdl-admin-search"><label for="pdl-admin-search-input">Quick PDF search</label><input id="pdl-admin-search-input" type="search" placeholder="Search title, document number, description or list…" autocomplete="off"><div id="pdl-admin-search-results" class="pdl-admin-search-results" aria-live="polite"></div></div>';

        if (!$lists) {
            echo '<div class="pdl-empty-state"><span class="dashicons dashicons-media-document"></span><h2>Your library is empty</h2><p>Create your first PDF list to start organizing documents.</p></div>';
            echo '</div>';
            return;
        }

        echo '<nav class="pdl-list-tabs" aria-label="PDF lists">';
        foreach ($lists as $list) {
            $count = (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $docs_table WHERE list_id=%d", $list->id));
            echo '<a class="pdl-list-tab ' . ((int)$list->id === $active_id ? 'is-active' : '') . '" href="' . esc_url(add_query_arg(['page'=>'pdl-lists','list'=>(int)$list->id], admin_url('admin.php'))) . '"><span class="pdl-tab-name">' . esc_html($list->name) . '</span><span class="pdl-tab-count">' . $count . '</span></a>';
        }
        echo '</nav>';

        foreach ($lists as $list) {
            if ((int)$list->id !== $active_id) continue;
            $sort_options = ['custom' => 'sort_order', 'date_added' => 'created_at', 'last_updated' => 'updated_at', 'name' => 'title', 'document_number' => 'document_number', 'document_date' => 'document_date', 'section' => 'section_id'];
            $sort_key = sanitize_key($_GET['pdl_sort'] ?? 'custom');
            if (!isset($sort_options[$sort_key])) $sort_key = 'date_added';
            $sort_column = $sort_options[$sort_key];
            $sort_direction = strtoupper(sanitize_key($_GET['pdl_order'] ?? 'desc')) === 'ASC' ? 'ASC' : 'DESC';
            $docs = $wpdb->get_results($wpdb->prepare("SELECT * FROM $docs_table WHERE list_id=%d ORDER BY $sort_column " . ($sort_key === "custom" ? "ASC, id ASC" : "$sort_direction, id DESC"), $list->id));
            $sections = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->table('sections')} WHERE list_id=%d ORDER BY sort_order ASC, id ASC", $list->id));
            $subscriber_count = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->table('subscribers')} WHERE list_id=0 AND status='confirmed'");
            echo '<section class="pdl-list-panel">';
            echo '<div class="pdl-list-header"><div><h2>' . esc_html($list->name) . '</h2><p>Shortcode <code>[pdf_list id="' . (int)$list->id . '"]</code> <button type="button" class="pdl-copy-shortcode" data-copy="[pdf_list id=&quot;' . (int)$list->id . '&quot;]">Copy</button></p></div><div class="pdl-list-meta"><span><strong>' . count($docs) . '</strong> PDFs</span><span><strong>' . $subscriber_count . '</strong> subscribers</span></div></div>';

            echo '<form method="post" class="pdl-list-name-form">';
            wp_nonce_field('pdl_update_list');
            echo '<input type="hidden" name="list_id" value="' . (int)$list->id . '"><label>PDF list main name <input type="text" name="list_name" value="' . esc_attr($list->name) . '" required></label>';
            submit_button('Save list name', 'secondary', 'pdl_update_list', false);
            echo '<span class="description">Changes the displayed name and email {list} value; shortcode ID remains ' . (int)$list->id . '.</span></form>';

            echo '<div class="pdl-management-grid"><div class="pdl-card"><div class="pdl-card-heading"><div><span class="pdl-card-icon dashicons dashicons-category"></span><h3>Sections</h3></div><span class="pdl-muted">' . count($sections) . ' total</span></div><form method="post" class="pdl-inline-form">';
            wp_nonce_field('pdl_add_section');
            echo '<input type="hidden" name="list_id" value="' . (int)$list->id . '"><input type="text" name="section_name" required placeholder="Add a section">';
            submit_button('Add section', 'secondary', 'pdl_add_section', false);
            echo '</form>';
            if ($sections) {
                echo '<div class="pdl-section-editor">';
                foreach ($sections as $section) {
                    echo '<form method="post" class="pdl-section-edit-form">';
                    wp_nonce_field('pdl_update_section');
                    echo '<input type="hidden" name="list_id" value="' . (int)$list->id . '"><input type="hidden" name="section_id" value="' . (int)$section->id . '"><input type="text" name="section_name" value="' . esc_attr($section->name) . '" aria-label="Section name">';
                    echo '<button class="button button-secondary" name="pdl_update_section" value="1">Save name</button></form>';
                }
                echo '</div>';
            }
            echo '</div><div class="pdl-card"><div class="pdl-card-heading"><div><span class="pdl-card-icon dashicons dashicons-upload"></span><h3>Add a PDF</h3></div><span class="pdl-muted">PDF only</span></div><form method="post" class="pdl-doc-form">';
            wp_nonce_field('pdl_add_document');
            echo '<input type="hidden" name="list_id" value="' . (int)$list->id . '"><input type="hidden" name="attachment_id" class="pdl-attachment-id">';
            echo '<button type="button" class="pdl-file-picker pdl-select-pdf"><span class="dashicons dashicons-pdf"></span><span class="pdl-selected-name">Choose a PDF from Media Library</span><span class="dashicons dashicons-arrow-right-alt2"></span></button>';
            echo '<div class="pdl-form-grid"><label>Section<select name="section_id"><option value="0">No section</option>';
            foreach ($sections as $section) echo '<option value="' . (int)$section->id . '">' . esc_html($section->name) . '</option>';
            echo '</select></label><label>Document number<input type="text" name="doc_number" placeholder="e.g. ETA-15/0344"></label><label class="pdl-field-wide">Title<input type="text" name="doc_title" placeholder="Optional display title"></label><label class="pdl-field-wide">Description<textarea name="doc_description" rows="2" placeholder="Short document description"></textarea></label><label>Date<input type="date" name="doc_date"></label></div>';
            echo '<div class="pdl-form-footer">';
            submit_button('Add PDF to list', 'primary', 'pdl_add_document', false);
            echo '</div></form></div></div>';

            echo '<div class="pdl-documents-card"><div class="pdl-documents-heading"><div><h3>Documents</h3><p>Your PDFs in this collection</p></div><span class="pdl-document-total">' . count($docs) . ' items</span></div>';
            echo '<form method="get" class="pdl-sort-form"><input type="hidden" name="page" value="pdl-lists"><input type="hidden" name="list" value="' . (int)$list->id . '"><label>Sort by <select name="pdl_sort">';
            $sort_labels = ['custom'=>'Custom / drag to reorder','date_added'=>'Date added','last_updated'=>'Last updated','name'=>'Name / title','document_number'=>'Document number','document_date'=>'Document date','section'=>'Section'];
            foreach ($sort_labels as $key=>$label) echo '<option value="' . esc_attr($key) . '" ' . selected($sort_key,$key,false) . '>' . esc_html($label) . '</option>';
            echo '</select></label><label>Order <select name="pdl_order"><option value="DESC" ' . selected($sort_direction,'DESC',false) . '>Newest / Z–A</option><option value="ASC" ' . selected($sort_direction,'ASC',false) . '>Oldest / A–Z</option></select></label><button class="button">Apply</button></form>';
            if ($docs) {
                echo '<div class="pdl-table-wrap"><table class="widefat pdl-documents-table"><thead><tr><th class="pdl-drag-col">Order</th><th>Document / name</th><th>Section</th><th>Date added / last updated</th><th class="pdl-actions-col">Actions</th></tr></thead><tbody>';
                foreach ($docs as $doc) {
                    $edit_url = add_query_arg(['page'=>'pdl-lists','list'=>(int)$list->id,'pdl_edit_doc'=>$doc->id], admin_url('admin.php'));
                    $del_url = wp_nonce_url(add_query_arg(['page'=>'pdl-lists','list'=>(int)$list->id,'pdl_delete_doc'=>$doc->id], admin_url('admin.php')), 'pdl_delete_doc_' . $doc->id);
                    $section_name = '';
                    foreach ($sections as $section) if ((int)$section->id === (int)$doc->section_id) { $section_name = $section->name; break; }
                    echo '<tr data-document-id="' . (int)$doc->id . '"><td class="pdl-drag-cell"><button type="button" class="pdl-drag-handle" aria-label="Drag to reorder PDF" title="Drag to reorder"><span class="dashicons dashicons-menu"></span></button></td><td><div class="pdl-document-name"><span class="dashicons dashicons-pdf"></span><div><strong>' . esc_html($doc->title) . '</strong><small>' . esc_html($doc->document_number ?: 'PDF document') . '</small></div></div></td><td>' . esc_html($section_name ?: '—') . '</td><td>' . esc_html(mysql2date(get_option('date_format'), $doc->updated_at)) . '</td><td><div class="pdl-row-actions"><button type="button" class="button pdl-edit-trigger" data-modal="pdl-edit-' . (int)$doc->id . '">Edit</button><a class="pdl-remove-link" href="' . esc_url($del_url) . '" onclick="return confirm(\'Remove this document?\')">Remove</a></div></td></tr>';
                }
                echo '</tbody></table></div><p class="pdl-reorder-status" aria-live="polite">Drag the handle to change the PDF order. Choose “Custom / drag to reorder” to use this order.</p>';
            } else {
                echo '<div class="pdl-empty-docs"><span class="dashicons dashicons-media-document"></span><strong>No PDFs in this list yet</strong><p>Add your first document using the form above.</p></div>';
            }
            $del_list = wp_nonce_url(add_query_arg(['page'=>'pdl-lists','pdl_delete_list'=>$list->id], admin_url('admin.php')), 'pdl_delete_list_' . $list->id);
            echo '<div class="pdl-list-footer"><span>Shortcode: <code>[pdf_list id="' . (int)$list->id . '"]</code></span><a href="' . esc_url($del_list) . '" onclick="return confirm(\'Delete this list, its documents and sections?\')">Delete this list</a></div></div>';

            foreach ($docs as $doc) $this->render_edit_document((int)$doc->id, true);
            echo '</section>';
        }
        echo '</div>';
    }


    public function ajax_reorder_documents() {
        if (!current_user_can('manage_options')) wp_send_json_error(['message' => 'Not allowed.'], 403);
        check_ajax_referer('pdl_reorder_documents', 'nonce');
        $list_id = absint($_POST['list_id'] ?? 0);
        $ids = array_values(array_filter(array_map('absint', (array) ($_POST['document_ids'] ?? []))));
        global $wpdb;
        $list_exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->table('lists')} WHERE id=%d", $list_id));
        if (!$list_exists || !$ids) wp_send_json_error(['message' => 'Invalid list or order.'], 400);
        $actual = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$this->table('documents')} WHERE list_id=%d", $list_id));
        $actual = array_map('intval', $actual);
        $sorted_ids = $ids; sort($sorted_ids); $sorted_actual = $actual; sort($sorted_actual);
        if ($sorted_ids !== $sorted_actual) wp_send_json_error(['message' => 'The PDF list changed. Refresh the page and try again.'], 409);
        foreach ($ids as $position => $doc_id) {
            $wpdb->update($this->table('documents'), ['sort_order' => $position + 1], ['id' => $doc_id, 'list_id' => $list_id], ['%d'], ['%d','%d']);
        }
        wp_send_json_success(['message' => 'PDF order saved.']);
    }

    public function ajax_admin_search() {
        if (!current_user_can('manage_options')) wp_send_json_error(['message' => 'Not allowed.'], 403);
        check_ajax_referer('pdl_admin_search', 'nonce');
        global $wpdb;
        $term = sanitize_text_field(wp_unslash($_POST['term'] ?? ''));
        if (function_exists('mb_strlen') ? mb_strlen($term) < 2 : strlen($term) < 2) wp_send_json_success(['html' => '']);
        $like = '%' . $wpdb->esc_like($term) . '%';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT d.id,d.list_id,d.title,d.document_number,d.description,d.attachment_id,l.name AS list_name
             FROM {$this->table('documents')} d
             INNER JOIN {$this->table('lists')} l ON l.id=d.list_id
             WHERE d.title LIKE %s OR d.document_number LIKE %s OR d.description LIKE %s OR l.name LIKE %s
             ORDER BY d.updated_at DESC LIMIT 30", $like,$like,$like,$like
        ));
        $html = '';
        foreach ($rows as $row) {
            $edit = add_query_arg(['page'=>'pdl-lists','list'=>(int)$row->list_id,'pdl_edit_doc'=>(int)$row->id], admin_url('admin.php'));
            $pdf = wp_get_attachment_url((int)$row->attachment_id);
            $html .= '<div class="pdl-search-result"><div><strong>' . esc_html($row->title) . '</strong><small>' . esc_html($row->list_name . ' · ' . ($row->document_number ?: 'No document number')) . '</small></div><a class="button button-small" href="' . esc_url($edit) . '">Edit</a>';
            if ($pdf) $html .= '<a class="button button-small" href="' . esc_url($pdf) . '" target="_blank" rel="noopener">Preview PDF</a>';
            $html .= '</div>';
        }
        if (!$rows) $html = '<p class="pdl-search-empty">No matching PDFs found.</p>';
        wp_send_json_success(['html' => $html]);
    }

    private function render_edit_document($id, $modal = false) {
        global $wpdb;
        $doc = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table('documents')} WHERE id=%d", $id));
        if (!$doc) return;
        $url = wp_get_attachment_url($doc->attachment_id);
        $sections = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->table('sections')} WHERE list_id=%d ORDER BY sort_order ASC, id ASC", $doc->list_id));
        if ($modal) echo '<div class="pdl-modal" id="pdl-edit-' . (int)$doc->id . '" aria-hidden="true"><div class="pdl-modal-backdrop" data-modal-close></div><div class="pdl-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="pdl-modal-title-' . (int)$doc->id . '"><div class="pdl-modal-header"><div><span class="pdl-eyebrow">EDIT DOCUMENT</span><h2 id="pdl-modal-title-' . (int)$doc->id . '">' . esc_html($doc->title) . '</h2></div><button type="button" class="pdl-modal-close" data-modal-close aria-label="Close">&times;</button></div>';
        echo '<form method="post" class="pdl-edit-form">';
        wp_nonce_field('pdl_update_document');
        echo '<input type="hidden" name="doc_id" value="' . (int)$doc->id . '"><input type="hidden" name="attachment_id" class="pdl-attachment-id" value="' . (int)$doc->attachment_id . '">';
        echo '<label class="pdl-edit-file-label">PDF file</label><button type="button" class="pdl-file-picker pdl-select-pdf"><span class="dashicons dashicons-pdf"></span><span class="pdl-selected-name">' . esc_html(basename((string)$url)) . '</span><span class="dashicons dashicons-refresh"></span></button>';
        echo '<div class="pdl-form-grid"><label>Section<select name="section_id"><option value="0">No section</option>';
        foreach ($sections as $section) echo '<option value="' . (int)$section->id . '" ' . selected((int)$doc->section_id, (int)$section->id, false) . '>' . esc_html($section->name) . '</option>';
        echo '</select></label><label>Document number<input name="doc_number" value="' . esc_attr($doc->document_number ?? '') . '"></label><label class="pdl-field-wide">Title<input name="doc_title" value="' . esc_attr($doc->title) . '"></label><label class="pdl-field-wide">Description<textarea rows="4" name="doc_description">' . esc_textarea($doc->description) . '</textarea></label><label>Date<input type="date" name="doc_date" value="' . esc_attr($doc->document_date ?? '') . '"></label></div>';
        echo '<div class="pdl-modal-footer"><button type="button" class="button" data-modal-close>Cancel</button>';
        submit_button('Save changes', 'primary', 'pdl_update_document', false);
        echo '</div></form>';
        if ($modal) echo '</div></div>';
    }

    public function register_privacy_exporter($exporters) {
        $exporters['pdl-subscriptions'] = [
            'exporter_friendly_name' => 'PDF Document List subscriptions',
            'callback' => [$this, 'privacy_export_subscriptions'],
        ];
        return $exporters;
    }

    public function privacy_export_subscriptions($email, $page = 1) {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT s.* FROM {$this->table('subscribers')} s WHERE s.email=%s ORDER BY s.id ASC",
            $email
        ));
        $data = [];
        foreach ($rows as $row) {
            $data[] = [
                'group_id' => 'pdl-subscriptions',
                'group_label' => 'PDF Document List subscriptions',
                'item_id' => 'pdl-sub-' . (int)$row->id,
                'data' => [
                    ['name' => 'Subscription', 'value' => 'All PDF document lists'], 
                    ['name' => 'Adres e-mail', 'value' => (string)$row->email],
                    ['name' => 'Subscription status', 'value' => (string)$row->status],
                    ['name' => 'Zapisz sięd at', 'value' => (string)$row->created_at],
                    ['name' => 'Confirmed at', 'value' => (string)$row->confirmed_at],
                ],
            ];
        }
        return ['data' => $data, 'done' => true];
    }

    public function register_privacy_eraser($erasers) {
        $erasers['pdl-subscriptions'] = [
            'eraser_friendly_name' => 'PDF Document List subscriptions',
            'callback' => [$this, 'privacy_erase_subscriptions'],
        ];
        return $erasers;
    }

    public function privacy_erase_subscriptions($email, $page = 1) {
        global $wpdb;
        $deleted = $wpdb->delete($this->table('subscribers'), ['email' => $email], ['%s']);
        $wpdb->delete($this->table('logs'), ['email' => $email], ['%s']);
        return [
            'items_removed' => (bool)$deleted,
            'items_retained' => false,
            'messages' => [],
            'done' => true,
        ];
    }

    public function handle_admin_actions() {
        if (!current_user_can('manage_options')) return;
        if (isset($_GET['pdl_export']) && $_GET['pdl_export'] === 'subscribers') {
            check_admin_referer('pdl_export_subscribers');
            global $wpdb;
            $rows = $wpdb->get_results("SELECT email,status,created_at,confirmed_at FROM {$this->table('subscribers')} WHERE list_id=0 ORDER BY id ASC", ARRAY_A);
            nocache_headers();
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="pdl-global-subscribers.csv"');
            $out = fopen('php://output', 'w');
            fputcsv($out, ['email','status','created_at','confirmed_at']);
            foreach ($rows as $row) fputcsv($out, $row);
            fclose($out);
            exit;
        }
        if (isset($_POST['pdl_remove_subscriber']) && check_admin_referer('pdl_remove_subscriber')) {
            global $wpdb;
            $wpdb->delete($this->table('subscribers'), ['id' => absint($_POST['subscriber_id'] ?? 0)]);
            add_settings_error('pdl', 'removed', 'Zapisz sięr deleted.', 'updated');
        }
    }

    public function render_subscribers() {
        if (!current_user_can('manage_options')) return;
        global $wpdb;
        settings_errors('pdl');
        $export = wp_nonce_url(add_query_arg(['page'=>'pdl-subscribers','pdl_export'=>'subscribers'], admin_url('admin.php')), 'pdl_export_subscribers');
        $subs = $wpdb->get_results("SELECT * FROM {$this->table('subscribers')} WHERE list_id=0 ORDER BY created_at DESC");
        echo '<div class="wrap"><h1>Global PDF subscribers & Notification History</h1>';
        echo '<p>Every confirmed subscriber receives notifications about changes in every PDF list on this website.</p>';
        echo '<p><a class="button" href="' . esc_url($export) . '">Export subscribers CSV</a></p>';
        echo '<h2>Subscribers</h2><table class="widefat striped"><thead><tr><th>Email</th><th>Status</th><th>Subscribed</th><th>Confirmed</th><th>Action</th></tr></thead><tbody>';
        foreach ($subs as $sub) {
            echo '<tr><td>' . esc_html($sub->email) . '</td><td>' . esc_html($sub->status) . '</td><td>' . esc_html($sub->created_at) . '</td><td>' . esc_html($sub->confirmed_at ?: '—') . '</td><td><form method="post">';
            wp_nonce_field('pdl_remove_subscriber');
            echo '<input type="hidden" name="subscriber_id" value="' . (int)$sub->id . '"><button class="button-link-delete" name="pdl_remove_subscriber" value="1" onclick="return confirm(\'Delete this subscriber?\')">Delete</button></form></td></tr>';
        }
        if (!$subs) echo '<tr><td colspan="5">No subscribers yet.</td></tr>';
        echo '</tbody></table><h2>Recent notification history (all lists)</h2>';
        $logs = $wpdb->get_results("SELECT g.*, l.name AS list_name FROM {$this->table('logs')} g LEFT JOIN {$this->table('lists')} l ON l.id=g.list_id ORDER BY g.id DESC LIMIT 200");
        echo '<table class="widefat striped"><thead><tr><th>Date</th><th>PDF list</th><th>Email</th><th>Event</th><th>Status</th><th>Detail</th></tr></thead><tbody>';
        foreach ($logs as $log) echo '<tr><td>' . esc_html($log->created_at) . '</td><td>' . esc_html($log->list_name ?: 'Deleted list') . '</td><td>' . esc_html($log->email) . '</td><td>' . esc_html($log->event_type) . '</td><td>' . esc_html($log->status) . '</td><td>' . esc_html($log->detail) . '</td></tr>';
        if (!$logs) echo '<tr><td colspan="6">No notification events yet.</td></tr>';
        echo '</tbody></table></div><p class="pdl-reorder-status" aria-live="polite">Drag the handle to change the PDF order. Choose “Custom / drag to reorder” to use this order.</p>';
    }

    public function scan_document_integrity() {
        global $wpdb;
        $cursor = absint(get_option('pdl_scan_cursor', 0));
        $docs = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->table('documents')} WHERE id>%d ORDER BY id ASC LIMIT 50", $cursor));
        if (!$docs) {
            update_option('pdl_scan_cursor', 0, false);
            return;
        }
        foreach ($docs as $doc) {
            update_option('pdl_scan_cursor', (int)$doc->id, false);
            $path = get_attached_file((int)$doc->attachment_id);
            if (!$path || !is_file($path) || !is_readable($path)) continue;
            $hash = hash_file('sha256', $path);
            if (!$hash || !is_string($hash) || hash_equals((string)$doc->file_hash, $hash)) continue;
            $wpdb->update($this->table('documents'), ['file_hash'=>$hash, 'updated_at'=>current_time('mysql')], ['id'=>$doc->id]);
            $this->notify_list((int)$doc->list_id, 'A PDF file was changed', $doc->title, (int)$doc->id, 'file_changed');
        }
    }

    public function render_settings() {
        if (!current_user_can('manage_options')) return;
        if (isset($_POST['pdl_test_email']) && check_admin_referer('pdl_test_email')) {
            $s = wp_parse_args(get_option('pdl_settings', []), ['unsubscribe_label' => 'Unsubscribe', 'update_label' => 'A PDF was updated', 'start_page' => home_url('/')]);
            $to = sanitize_email(wp_unslash($_POST['test_recipient'] ?? get_option('admin_email')));
            if (!is_email($to)) $to = get_option('admin_email');
            $sample_list = 'Example PDF list';
            $sample_changes = 'A PDF was updated: Example document';
            $sample_unsubscribe = home_url('/?pdl-preview-unsubscribe=1');
            $subject = str_replace('{list}', $sample_list, $s['subject'] ?? '[{list}] Document library update');
            $sample_changes = ($s['update_label'] ?: 'A PDF was updated') . ': Example document';
            $sample_unsubscribe = ($s['unsubscribe_label'] ?: 'Unsubscribe') . ': ' . $sample_unsubscribe;
            $body = str_replace(['{list}','{changes}','{unsubscribe}','{page_url}'], [$sample_list,$sample_changes,$sample_unsubscribe,home_url('/')], $s['message'] ?? '');
            $headers = [];
            $from_email = sanitize_email($s['from_email'] ?? '');
            $from_name = sanitize_text_field($s['from_name'] ?? '');
            if (is_email($from_email)) $headers[] = 'From: ' . ($from_name ?: get_bloginfo('name')) . ' <' . $from_email . '>';
            $ok = wp_mail($to, $subject, $body, $headers);
            echo '<div class="notice notice-' . ($ok ? 'success' : 'error') . '"><p>' . ($ok ? 'Test email handed to WordPress mail transport.' : 'WordPress could not send the test email. Check SMTP configuration.') . '</p></div>';
        }
        if (isset($_POST['pdl_save_settings']) && check_admin_referer('pdl_save_settings')) {
            $settings = [
                'from_name' => sanitize_text_field(wp_unslash($_POST['from_name'] ?? '')),
                'from_email' => sanitize_email(wp_unslash($_POST['from_email'] ?? '')),
                'subject' => sanitize_text_field(wp_unslash($_POST['subject'] ?? '')),
                'message' => sanitize_textarea_field(wp_unslash($_POST['message'] ?? '')),
                'unsubscribe_label' => sanitize_text_field(wp_unslash($_POST['unsubscribe_label'] ?? 'Unsubscribe')),
                'update_label' => sanitize_text_field(wp_unslash($_POST['update_label'] ?? 'A PDF was updated')),
                'start_page' => esc_url_raw(wp_unslash($_POST['start_page'] ?? home_url('/'))),
                'confirm_title' => sanitize_text_field(wp_unslash($_POST['confirm_title'] ?? 'Subscription confirmed')),
                'confirm_message' => sanitize_textarea_field(wp_unslash($_POST['confirm_message'] ?? 'Your email address has been verified. You will now receive notifications about updates to PDF document lists.')),
                'confirm_invalid_title' => sanitize_text_field(wp_unslash($_POST['confirm_invalid_title'] ?? 'Confirmation link unavailable')),
                'confirm_invalid_message' => sanitize_textarea_field(wp_unslash($_POST['confirm_invalid_message'] ?? 'This confirmation link is invalid or has already been used. You can return to the website using the button below.')),
                'unsubscribe_title' => sanitize_text_field(wp_unslash($_POST['unsubscribe_title'] ?? 'Subscription cancelled')),
                'unsubscribe_message' => sanitize_textarea_field(wp_unslash($_POST['unsubscribe_message'] ?? 'Your subscription to global PDF document updates has been cancelled.')),
                'unsubscribe_invalid_title' => sanitize_text_field(wp_unslash($_POST['unsubscribe_invalid_title'] ?? 'Unsubscribe link unavailable')),
                'unsubscribe_invalid_message' => sanitize_textarea_field(wp_unslash($_POST['unsubscribe_invalid_message'] ?? 'This unsubscribe link is invalid or has already been used.')),
                'page_button_label' => sanitize_text_field(wp_unslash($_POST['page_button_label'] ?? 'Return to website')),
                'page_bg' => sanitize_hex_color(wp_unslash($_POST['page_bg'] ?? '#eef4ff')) ?: '#eef4ff',
                'page_card_bg' => sanitize_hex_color(wp_unslash($_POST['page_card_bg'] ?? '#ffffff')) ?: '#ffffff',
                'page_text_color' => sanitize_hex_color(wp_unslash($_POST['page_text_color'] ?? '#172033')) ?: '#172033',
                'page_muted_color' => sanitize_hex_color(wp_unslash($_POST['page_muted_color'] ?? '#5d687b')) ?: '#5d687b',
                'page_accent_color' => sanitize_hex_color(wp_unslash($_POST['page_accent_color'] ?? '#315eea')) ?: '#315eea',
                'page_icon_bg' => sanitize_hex_color(wp_unslash($_POST['page_icon_bg'] ?? '#e8f8ef')) ?: '#e8f8ef',
                'page_icon_color' => sanitize_hex_color(wp_unslash($_POST['page_icon_color'] ?? '#16834a')) ?: '#16834a',
                'page_card_radius' => min(40, max(0, absint($_POST['page_card_radius'] ?? 22))),
                'page_button_radius' => min(30, max(0, absint($_POST['page_button_radius'] ?? 12))),
            ];
            update_option('pdl_settings', $settings);
            echo '<div class="notice notice-success"><p>Settings saved.</p></div>';
        }
        $s = wp_parse_args(get_option('pdl_settings', []), ['unsubscribe_label' => 'Unsubscribe', 'update_label' => 'A PDF was updated', 'start_page' => home_url('/')]);
        echo '<div class="wrap"><h1>PDF List Email Settings</h1><form method="post">';
        wp_nonce_field('pdl_save_settings');
        echo '<table class="form-table"><tr><th>Sender name</th><td><input class="regular-text" name="from_name" value="' . esc_attr($s['from_name'] ?? '') . '"></td></tr>';
        echo '<tr><th>Sender email</th><td><input type="email" class="regular-text" name="from_email" value="' . esc_attr($s['from_email'] ?? '') . '"></td></tr>';
        echo '<tr><th>Update notification wording</th><td><input class="regular-text" name="update_label" value="' . esc_attr($s['update_label']) . '"><p class="description">Replaces the default “A PDF was updated” wording in subscriber notifications.</p></td></tr>';
        echo '<tr><th>Unsubscribe link label</th><td><input class="regular-text" name="unsubscribe_label" value="' . esc_attr($s['unsubscribe_label']) . '"><p class="description">Text shown immediately before the unsubscribe URL.</p></td></tr>';
        echo '<tr><th>Start page URL</th><td><input type="url" class="large-text" name="start_page" value="' . esc_attr($s['start_page']) . '"><p class="description">Where visitors are sent after the subscription confirmation countdown.</p></td></tr>';
        echo '<tr><th>Email subject</th><td><input class="large-text" name="subject" value="' . esc_attr($s['subject'] ?? '') . '"></td></tr>';
        echo '<tr><th>Email body</th><td><textarea class="large-text" rows="10" name="message">' . esc_textarea($s['message'] ?? '') . '</textarea><p class="description">Placeholders: {list}, {changes}, {unsubscribe}, {page_url}. The preview below shows sample substitutions. The test email uses this saved template. SMTP is configured separately.</p></td></tr>';
        echo '<tr><th colspan="2"><h2>Subscription endpoint pages</h2><p class="description">Edit the text shown after a visitor confirms or cancels a subscription, including invalid/expired links.</p></th></tr>';
        $page_fields = [
            'confirm_title' => ['Confirmation success title', 'Subscription confirmed'],
            'confirm_message' => ['Confirmation success message', 'Your email address has been verified. You will now receive notifications about updates to PDF document lists.'],
            'confirm_invalid_title' => ['Confirmation invalid-link title', 'Confirmation link unavailable'],
            'confirm_invalid_message' => ['Confirmation invalid-link message', 'This confirmation link is invalid or has already been used. You can return to the website using the button below.'],
            'unsubscribe_title' => ['Unsubscribe success title', 'Subscription cancelled'],
            'unsubscribe_message' => ['Unsubscribe success message', 'Your subscription to global PDF document updates has been cancelled.'],
            'unsubscribe_invalid_title' => ['Unsubscribe invalid-link title', 'Unsubscribe link unavailable'],
            'unsubscribe_invalid_message' => ['Unsubscribe invalid-link message', 'This unsubscribe link is invalid or has already been used.'],
        ];
        foreach ($page_fields as $key => $field) {
            $value = $s[$key] ?? $field[1];
            echo '<tr><th><label for="' . esc_attr($key) . '">' . esc_html($field[0]) . '</label></th><td>';
            if (strpos($key, '_message') !== false) {
                echo '<textarea class="large-text" rows="3" id="' . esc_attr($key) . '" name="' . esc_attr($key) . '">' . esc_textarea($value) . '</textarea>';
            } else {
                echo '<input class="regular-text" id="' . esc_attr($key) . '" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '">';
            }
            echo '</td></tr>';
        }
        echo '<tr><th><label for="page_button_label">Return button label</label></th><td><input class="regular-text" id="page_button_label" name="page_button_label" value="' . esc_attr($s['page_button_label'] ?? 'Return to website') . '"></td></tr>';
        echo '<tr><th colspan="2"><h2>Endpoint page appearance</h2><p class="description">These visual settings apply consistently to both confirmation and unsubscribe pages.</p></th></tr>';
        $colors = [
            'page_bg' => ['Page background', '#eef4ff'],
            'page_card_bg' => ['Card background', '#ffffff'],
            'page_text_color' => ['Heading / main text', '#172033'],
            'page_muted_color' => ['Message text', '#5d687b'],
            'page_accent_color' => ['Button color', '#315eea'],
            'page_icon_bg' => ['Icon background', '#e8f8ef'],
            'page_icon_color' => ['Icon color', '#16834a'],
        ];
        foreach ($colors as $key => $field) {
            echo '<tr><th><label for="' . esc_attr($key) . '">' . esc_html($field[0]) . '</label></th><td><input type="color" id="' . esc_attr($key) . '" name="' . esc_attr($key) . '" value="' . esc_attr($s[$key] ?? $field[1]) . '"></td></tr>';
        }
        echo '<tr><th><label for="page_card_radius">Card corner radius</label></th><td><input type="number" min="0" max="40" id="page_card_radius" name="page_card_radius" value="' . esc_attr($s['page_card_radius'] ?? 22) . '"> px</td></tr>';
        echo '<tr><th><label for="page_button_radius">Button corner radius</label></th><td><input type="number" min="0" max="30" id="page_button_radius" name="page_button_radius" value="' . esc_attr($s['page_button_radius'] ?? 12) . '"> px</td></tr></table>';
        submit_button('Zapisz ustawienia wiadomości i stron', 'primary', 'pdl_save_settings');
        echo '</form><form method="post" class="pdl-test-email-form">'; wp_nonce_field('pdl_test_email');
        echo '<p><label>Send a rendered test email to <input type="email" name="test_recipient" value="' . esc_attr(get_option('admin_email')) . '" class="regular-text"></label></p>';
        submit_button('Send exact-template test email', 'secondary', 'pdl_test_email');
        echo '</form><div class="pdl-email-preview"><h2>Rendered email preview</h2><p>This uses sample values for the placeholders below. The saved subject and body above are the template used for real subscriber notifications.</p><p><strong>Subject:</strong> <span id="pdl-email-preview-subject"></span></p><pre id="pdl-email-preview-body"></pre></div></div>';
    }

    public function shortcode($atts) {
        global $wpdb;
        $atts = shortcode_atts(['id' => 0], $atts, 'pdf_list');
        $list_id = absint($atts['id']);
        $list = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table('lists')} WHERE id=%d", $list_id));
        if (!$list) return '';
        wp_enqueue_style('pdl-front');
        wp_enqueue_script('pdl-front');
        wp_localize_script('pdl-front', 'PDL', ['ajaxUrl' => admin_url('admin-ajax.php')]);
        $nonce = wp_create_nonce(self::NONCE_ACTION);
        $docs = $this->get_documents($list_id, '');
        ob_start(); ?>
        <section class="pdl-library" data-list="<?php echo esc_attr($list_id); ?>" data-nonce="<?php echo esc_attr($nonce); ?>">
            <label class="pdl-search-label"><?php esc_html_e('Szukaj dokumentu', 'pdf-document-lists'); ?>
                <input class="pdl-search" type="search" placeholder="<?php esc_attr_e('Wpisz numer lub opis…', 'pdf-document-lists'); ?>">
            </label>
            <div class="pdl-results"><?php echo $this->render_list_sections($list_id, $docs); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
            <div class="pdl-subscribe">
                <h3><?php esc_html_e('Otrzymuj powiadomienia o zmianach wszystkich list PDF', 'pdf-document-lists'); ?></h3>
                <form class="pdl-subscribe-form">
                    <label><span class="screen-reader-text"><?php esc_html_e('Adres e-mail', 'pdf-document-lists'); ?></span>
                        <input type="email" name="email" required placeholder="twoj@email.pl">
                    </label>
                    <button type="submit"><?php esc_html_e('Zapisz się', 'pdf-document-lists'); ?></button>
                    <p class="pdl-message" aria-live="polite"></p>
                    <p class="pdl-privacy"><?php esc_html_e('Subskrypcja jest globalna: otrzymasz powiadomienia o zmianach na wszystkich listach PDF w tej witrynie. Na podany adres wyślemy wiadomość z linkiem potwierdzającym zapis.', 'pdf-document-lists'); ?></p>
                </form>
            </div>
        </section>
        <?php return ob_get_clean();
    }

    private function sanitize_document_date($value) {
        $value = sanitize_text_field(wp_unslash($value));
        if ($value === '') return null;
        $date = date_create_from_format('Y-m-d', $value);
        return ($date && $date->format('Y-m-d') === $value) ? $value : null;
    }

    private function get_documents($list_id, $search) {
        global $wpdb;
        $table = $this->table('documents');
        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            return $wpdb->get_results($wpdb->prepare("SELECT d.* FROM $table d LEFT JOIN {$this->table('sections')} s ON s.id=d.section_id WHERE d.list_id=%d AND (d.title LIKE %s OR d.document_number LIKE %s OR d.description LIKE %s) ORDER BY COALESCE(s.sort_order,999999), s.id, d.sort_order ASC, d.title ASC", $list_id, $like, $like, $like));
        }
        return $wpdb->get_results($wpdb->prepare("SELECT d.* FROM $table d LEFT JOIN {$this->table('sections')} s ON s.id=d.section_id WHERE d.list_id=%d ORDER BY COALESCE(s.sort_order,999999), s.id, d.sort_order ASC, d.title ASC", $list_id));
    }

    private function render_documents($docs) {
        if (!$docs) return '<p class="pdl-empty">Nie znaleziono dokumentów.</p>';
        $out = '<div class="pdl-table-wrap"><table class="pdl-table"><thead><tr><th scope="col">Numer</th><th scope="col">Opis</th><th scope="col">Data</th><th scope="col">Link</th></tr></thead><tbody>';
        foreach ($docs as $doc) {
            $url = wp_get_attachment_url($doc->attachment_id);
            if (!$url) continue;
            $number = trim((string)($doc->document_number ?? ''));
            if ($number === '') $number = (string)$doc->title;
            $date = !empty($doc->document_date) ? mysql2date('Y-m-d', $doc->document_date) : '';
            $out .= '<tr class="pdl-document">';
            $out .= '<th scope="row" class="pdl-number">' . esc_html($number) . '</th>';
            $out .= '<td class="pdl-description">' . esc_html($doc->description) . '</td>';
            $out .= '<td class="pdl-date">' . esc_html($date) . '</td>';
            $out .= '<td class="pdl-link"><a href="' . esc_url($url) . '" target="_blank" rel="noopener">POBIERZ</a></td>';
            $out .= '</tr>';
        }
        return $out . '</tbody></table></div>';
    }

    private function render_list_sections($list_id, $docs) {
        global $wpdb;
        $sections = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table('sections')} WHERE list_id=%d ORDER BY sort_order ASC, id ASC",
            $list_id
        ));
        $groups = [];
        foreach ($docs as $doc) {
            $section_id = (int) ($doc->section_id ?? 0);
            if (!isset($groups[$section_id])) $groups[$section_id] = [];
            $groups[$section_id][] = $doc;
        }

        if (!$docs) return '<p class="pdl-empty">Nie znaleziono dokumentów.</p>';
        $out = '';
        $known = [];
        foreach ($sections as $section) {
            $sid = (int) $section->id;
            $known[$sid] = true;
            if (empty($groups[$sid])) continue;
            $out .= '<section class="pdl-document-section"><h3 class="pdl-section-title">' . esc_html($section->name) . '</h3>';
            $out .= $this->render_documents($groups[$sid]) . '</section>';
        }
        if (!empty($groups[0])) {
            $out .= '<section class="pdl-document-section">';
            if ($sections) $out .= '<h3 class="pdl-section-title">Other documents</h3>';
            $out .= $this->render_documents($groups[0]) . '</section>';
        }
        // Gracefully display documents if a section was removed or data is inconsistent.
        foreach ($groups as $sid => $items) {
            if ($sid !== 0 && !isset($known[$sid])) $out .= $this->render_documents($items);
        }
        return $out ?: '<p class="pdl-empty">Nie znaleziono dokumentów.</p>';
    }

    public function ajax_search() {
        check_ajax_referer(self::NONCE_ACTION, 'nonce');
        $list_id = absint($_POST['list_id'] ?? 0);
        $term = sanitize_text_field(wp_unslash($_POST['term'] ?? ''));
        global $wpdb;
        $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->table('lists')} WHERE id=%d", $list_id));
        if (!$exists) wp_send_json_error(['message' => 'Invalid list.'], 404);
        wp_send_json_success(['html' => $this->render_list_sections($list_id, $this->get_documents($list_id, $term))]);
    }

    public function ajax_subscribe() {
        check_ajax_referer(self::NONCE_ACTION, 'nonce');
        $list_id = absint($_POST['list_id'] ?? 0);
        $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        if (!$list_id || !is_email($email)) wp_send_json_error(['message' => 'Podaj prawidłowy adres e-mail.'], 400);
        $rate_key = 'pdl_sub_' . hash('sha256', strtolower($email));
        if (get_transient($rate_key)) wp_send_json_error(['message' => 'Wiadomość potwierdzająca została już niedawno wysłana. Spróbuj ponownie za minutę.'], 429);
        set_transient($rate_key, 1, MINUTE_IN_SECONDS);
        global $wpdb;
        $list = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table('lists')} WHERE id=%d", $list_id));
        if (!$list) wp_send_json_error(['message' => 'List not found.'], 404);
        $table = $this->table('subscribers');
        $existing = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE list_id=0 AND email=%s", $email));
        if ($existing && $existing->status === 'confirmed') wp_send_json_success(['message' => 'This email is already subscribed to global PDF updates.']);
        $verify = wp_generate_password(48, false, false);
        $unsub = $existing ? $existing->unsubscribe_token : wp_generate_password(48, false, false);
        $data = ['verify_token' => $verify, 'unsubscribe_token' => $unsub, 'status' => 'pending', 'created_at' => current_time('mysql')];
        if ($existing) $wpdb->update($table, $data, ['id' => $existing->id]);
        else $wpdb->insert($table, array_merge($data, ['list_id' => 0, 'email' => $email]));
        $verify_url = add_query_arg(['action' => 'pdl_verify', 'token' => $verify], admin_url('admin-post.php'));
        $subject = 'Confirm your subscription to global PDF updates';
        $body = "Please confirm your subscription to receive updates about all PDF document lists on this website by visiting:\n\n{$verify_url}\n\nIf you did not request this, ignore this email.";
        if (!wp_mail($email, $subject, $body)) wp_send_json_error(['message' => 'Nie udało się wysłać wiadomości potwierdzającej. Spróbuj ponownie później.'], 500);
        wp_send_json_success(['message' => 'Sprawdź skrzynkę pocztową i potwierdź subskrypcję.']);
    }

    public function verify_subscription() {
        global $wpdb;
        $token = sanitize_text_field(wp_unslash($_GET['token'] ?? ''));
        $table = $this->table('subscribers');
        $sub = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE verify_token=%s AND status='pending'", $token));
        $settings = wp_parse_args(get_option('pdl_settings', []), ['start_page' => home_url('/')]);
        $start_page = wp_validate_redirect(esc_url_raw($settings['start_page']), home_url('/'));
        if ($sub) {
            $wpdb->update($table, ['status' => 'confirmed', 'verify_token' => '', 'confirmed_at' => current_time('mysql')], ['id' => $sub->id]);
            $this->render_subscription_page('confirm', $start_page);
        }
        $this->render_subscription_page('confirm_invalid');
    }

    private function render_subscription_page($page_type, $redirect_url = '') {
        $defaults = [
            'confirm_title' => 'Subscription confirmed',
            'confirm_message' => 'Your email address has been verified. You will now receive notifications about updates to PDF document lists.',
            'confirm_invalid_title' => 'Confirmation link unavailable',
            'confirm_invalid_message' => 'This confirmation link is invalid or has already been used. You can return to the website using the button below.',
            'unsubscribe_title' => 'Subscription cancelled',
            'unsubscribe_message' => 'Your subscription to global PDF document updates has been cancelled.',
            'unsubscribe_invalid_title' => 'Unsubscribe link unavailable',
            'unsubscribe_invalid_message' => 'This unsubscribe link is invalid or has already been used.',
            'page_button_label' => 'Return to website',
            'page_bg' => '#eef4ff', 'page_card_bg' => '#ffffff',
            'page_text_color' => '#172033', 'page_muted_color' => '#5d687b',
            'page_accent_color' => '#315eea', 'page_icon_bg' => '#e8f8ef',
            'page_icon_color' => '#16834a', 'page_card_radius' => 22,
            'page_button_radius' => 12,
        ];
        $settings = wp_parse_args(get_option('pdl_settings', []), $defaults);
        $map = [
            'confirm' => ['confirm_title', 'confirm_message', true],
            'confirm_invalid' => ['confirm_invalid_title', 'confirm_invalid_message', false],
            'unsubscribe' => ['unsubscribe_title', 'unsubscribe_message', false],
            'unsubscribe_invalid' => ['unsubscribe_invalid_title', 'unsubscribe_invalid_message', false],
        ];
        if (!isset($map[$page_type])) $page_type = 'confirm_invalid';
        [$title_key, $message_key, $show_countdown] = $map[$page_type];
        $title = trim((string)$settings[$title_key]) ?: $defaults[$title_key];
        $message = trim((string)$settings[$message_key]) ?: $defaults[$message_key];
        $site_name = get_bloginfo('name');
        $safe_redirect = $show_countdown && $redirect_url ? wp_validate_redirect(esc_url_raw($redirect_url), home_url('/')) : '';
        $button_label = trim((string)$settings['page_button_label']) ?: 'Return to website';
        $card_radius = min(40, max(0, absint($settings['page_card_radius'])));
        $button_radius = min(30, max(0, absint($settings['page_button_radius'])));
        status_header(200);
        nocache_headers();
        echo '<!doctype html><html lang="' . esc_attr(str_replace('_', '-', get_locale())) . '"><head><meta charset="' . esc_attr(get_bloginfo('charset')) . '"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html($title) . ' – ' . esc_html($site_name) . '</title>';
        if ($safe_redirect) echo '<meta http-equiv="refresh" content="5;url=' . esc_attr($safe_redirect) . '">';
        echo '<style>
            *{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;background:' . esc_attr($settings['page_bg']) . ';font-family:Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;color:' . esc_attr($settings['page_text_color']) . '}
            .pdl-confirm{width:min(100%,560px);background:' . esc_attr($settings['page_card_bg']) . ';border:1px solid rgba(100,116,139,.16);border-radius:' . $card_radius . 'px;padding:48px 42px;text-align:center;box-shadow:0 24px 70px rgba(24,44,80,.12)}
            .pdl-icon{width:72px;height:72px;margin:0 auto 24px;border-radius:50%;display:grid;place-items:center;background:' . esc_attr($settings['page_icon_bg']) . ';color:' . esc_attr($settings['page_icon_color']) . ';font-size:36px;font-weight:700}
            h1{font-size:clamp(25px,5vw,34px);line-height:1.15;letter-spacing:-.03em;margin:0 0 14px}p{font-size:16px;line-height:1.65;color:' . esc_attr($settings['page_muted_color']) . ';margin:0 0 24px}
            .pdl-count{font-size:14px;color:' . esc_attr($settings['page_muted_color']) . ';margin:0 0 22px}.pdl-count strong{color:' . esc_attr($settings['page_text_color']) . '}
            .pdl-button{display:inline-flex;align-items:center;justify-content:center;min-height:48px;padding:0 24px;border-radius:' . $button_radius . 'px;background:' . esc_attr($settings['page_accent_color']) . ';color:#fff;text-decoration:none;font-weight:650;box-shadow:0 8px 18px rgba(49,94,234,.2)}.pdl-button:hover{filter:brightness(.92);color:#fff}
            .pdl-brand{margin-top:26px;font-size:12px;color:' . esc_attr($settings['page_muted_color']) . '}
            @media(max-width:480px){.pdl-confirm{padding:36px 24px;border-radius:' . min($card_radius, 18) . 'px}}
        </style></head><body><main class="pdl-confirm"><div class="pdl-icon" aria-hidden="true">&#10003;</div><h1>' . esc_html($title) . '</h1><p>' . esc_html($message) . '</p>';
        if ($safe_redirect) {
            echo '<div class="pdl-count">Redirecting to the start page in <strong id="pdl-countdown">5</strong> seconds…</div><a class="pdl-button" href="' . esc_url($safe_redirect) . '">' . esc_html($button_label) . '</a>';
            echo '<script>(function(){var n=5,e=document.getElementById("pdl-countdown"),u=' . wp_json_encode($safe_redirect) . ';var t=setInterval(function(){n--;if(e)e.textContent=n;if(n<=0){clearInterval(t);window.location.href=u;}},1000);})();</script>';
        } else {
            echo '<a class="pdl-button" href="' . esc_url(home_url('/')) . '">' . esc_html($button_label) . '</a>';
        }
        echo '<div class="pdl-brand">' . esc_html($site_name) . '</div></main></body></html>';
        exit;
    }

    public function unsubscribe() {
        global $wpdb;
        $token = sanitize_text_field(wp_unslash($_GET['token'] ?? ''));
        $table = $this->table('subscribers');
        $sub = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE unsubscribe_token=%s AND status='confirmed'", $token));
        if ($sub) {
            $wpdb->update($table, ['status' => 'unsubscribed'], ['id' => $sub->id]);
            $this->render_subscription_page('unsubscribe');
        }
        $this->render_subscription_page('unsubscribe_invalid');
    }

    private function notify_list($list_id, $change, $document_title, $document_id = 0, $event_type = 'document_update') {
        global $wpdb;
        $list = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table('lists')} WHERE id=%d", $list_id));
        if (!$list) return;
        $subs = $wpdb->get_results("SELECT * FROM {$this->table('subscribers')} WHERE list_id=0 AND status='confirmed'");
        $settings = get_option('pdl_settings', []);
        $subject = str_replace('{list}', $list->name, $settings['subject'] ?? '[{list}] Document library update');
        $unsubscribe_base = add_query_arg('action', 'pdl_unsubscribe', admin_url('admin-post.php'));
        foreach ($subs as $sub) {
            $unsubscribe = add_query_arg('token', rawurlencode($sub->unsubscribe_token), $unsubscribe_base);
            $unsubscribe_label = trim((string)($settings['unsubscribe_label'] ?? 'Unsubscribe')) ?: 'Unsubscribe';
            $update_label = trim((string)($settings['update_label'] ?? 'A PDF was updated')) ?: 'A PDF was updated';
            if (stripos($change, 'A PDF was updated') === 0) $change = $update_label . substr($change, strlen('A PDF was updated'));
            $changes = $change . ': ' . $document_title;
            $body = str_replace(
                ['{list}', '{changes}', '{unsubscribe}', '{page_url}'],
                [$list->name, $changes, $unsubscribe_label . ': ' . $unsubscribe, home_url('/')],
                $settings['message'] ?? "{changes}\n\n{unsubscribe}"
            );
            $headers = [];
            $from_email = sanitize_email($settings['from_email'] ?? '');
            $from_name = sanitize_text_field($settings['from_name'] ?? '');
            if (is_email($from_email)) $headers[] = 'From: ' . ($from_name ?: get_bloginfo('name')) . ' <' . $from_email . '>';
            $sent = wp_mail($sub->email, $subject, $body, $headers);
            $wpdb->insert($this->table('logs'), ['list_id'=>$list_id, 'document_id'=>$document_id, 'email'=>$sub->email, 'event_type'=>$event_type, 'status'=>$sent ? 'sent' : 'failed', 'detail'=>$changes, 'created_at'=>current_time('mysql')]);
        }
    }
}
new PDL_PDF_Document_Lists();
