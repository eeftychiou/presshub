<?php
/**
 * PressHub AI Editor — Settings render module (Concern #2 split).
 *
 * Extracted from class-settings.php in T3. Contains every public/private
 * method whose responsibility is to produce HTML for the admin settings
 * page, plus the esc_attr_safe / esc_html_safe / mask_key helpers used
 * inside those render methods.
 *
 * Status: dead code in T3. The PressHub_AI_Settings facade still owns
 * the entire render surface; this class is not yet referenced anywhere.
 * T5 will reduce the facade to a thin forwarder shell that delegates
 * render_* calls into this module.
 *
 * @package presshub-ai-editor
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-capabilities.php';
require_once __DIR__ . '/class-settings-sections.php';
require_once __DIR__ . '/class-podcast-translations.php';
require_once __DIR__ . '/class-secret-field.php';
require_once __DIR__ . '/class-connection-status.php';
require_once __DIR__ . '/class-setup-check.php';

require_once __DIR__ . '/class-provider-defaults.php';
require_once __DIR__ . '/class-provider-store.php';
require_once __DIR__ . '/class-settings-storage.php';

class PressHub_AI_Settings_Render {

    /**
     * Capability gate, mirrored from the facade so render_settings_page() can
     * call $this->settings_cap() without depending on the facade.
     * Filterable for sites that delegate settings to a custom role.
     */
    public function settings_cap(): string {
        return PressHub_Capabilities::manage();
    }

    /**
     * #309 (E2): the result of a save made without JavaScript (admin-post),
     * shown once after the redirect back to the section.
     */
    private function render_section_post_result( string $section ): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reads a flag set by our own redirect.
        if ( empty( $_GET['presshub_saved'] ) || ! function_exists( 'get_current_user_id' ) ) {
            return;
        }
        $key    = PressHub_Settings_Sections::post_result_key( (int) get_current_user_id() );
        $result = get_transient( $key );
        delete_transient( $key );
        if ( ! is_array( $result ) || ( $result['section'] ?? '' ) !== $section ) {
            return;
        }
        if ( ! empty( $result['ok'] ) ) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'presshub-ai-editor' ) . '</p>';
            foreach ( (array) ( $result['model_warnings'] ?? [] ) as $warning ) {
                echo '<p>' . esc_html( (string) $warning ) . '</p>';
            }
            echo '</div>';
            return;
        }
        echo '<div class="notice notice-error"><p>' . esc_html( (string) ( $result['message'] ?? __( 'Not saved.', 'presshub-ai-editor' ) ) ) . '</p>';
        if ( ! empty( $result['field_errors'] ) ) {
            echo '<ul>';
            foreach ( (array) $result['field_errors'] as $option => $message ) {
                $label = class_exists( 'PressHub_Model_Tasks' ) ? (string) PressHub_Model_Tasks::label_of( (string) $option ) : '';
                if ( '' === $label ) {
                    $entry = PressHub_Settings_Registry::get( (string) $option );
                    $label = (string) ( $entry['label'] ?? $option );
                }
                echo '<li><a href="#' . esc_attr( (string) $option ) . '">' . esc_html( $label ) . '</a>: ' . esc_html( (string) $message ) . '</li>';
            }
            echo '</ul>';
        }
        echo '</div>';
    }

    /**
     * Slug sanitizer, mirrored from the facade so render_providers_grid() can
     * call self::sanitize_slug() without depending on the facade.
     */
    public static function sanitize_slug( $value ): string {
        $value = (string) $value;
        $value = strtolower( trim( $value ) );
        return preg_replace( '/[^a-z0-9_\-]/', '', $value );
    }

    public function render_settings_page() {
        if ( ! current_user_can( $this->settings_cap() ) ) {
            wp_die( esc_html__( 'You do not have permission to view PressHub AI settings.', 'presshub-ai-editor' ) );
        }

        $this->register_help_tab();

        $section = PressHub_Settings_Sections::current();
        $defs    = PressHub_Settings_Sections::definitions();
        $label   = PressHub_Settings_Sections::label( $section );
        $groups  = PressHub_Settings_Sections::visible_groups( $section );

        if ( function_exists( 'settings_errors' ) ) {
            settings_errors();
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- notice after the Social prompts reset.
        $prompts_reset = isset( $_GET['message'] ) && 'prompts_reset' === $_GET['message'];
        ?>
        <div class="wrap presshub-ai-settings-wrap presshub-settings-page" id="presshub-settings-page" data-section="<?php echo esc_attr( $section ); ?>">
            <h1><?php echo esc_html__( 'PressHub — Settings', 'presshub-ai-editor' ); ?></h1>
            <hr class="wp-header-end" />
            <?php $this->render_section_post_result( $section ); ?>
            <?php if ( $prompts_reset ) : ?>
                <div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'All prompts and templates have been restored to their defaults.', 'presshub-ai-editor' ); ?></p></div>
            <?php endif; ?>
            <?php $this->render_whats_new_panel(); ?>

            <div class="presshub-settings-layout">
                <?php $this->render_section_nav( $section ); ?>

                <div class="presshub-settings-main" id="presshub-settings-main">
                    <h2 class="presshub-settings-section-title" id="presshub-settings-section-title"><?php echo esc_html( $label ); ?></h2>
                    <p class="presshub-settings-section-intro"><?php echo esc_html( (string) ( $defs[ $section ]['intro'] ?? '' ) ); ?></p>

                    <div id="presshub-settings-error-summary" class="notice notice-error presshub-error-summary" tabindex="-1" hidden>
                        <h3 class="presshub-error-summary-title"><?php echo esc_html__( 'There is a problem', 'presshub-ai-editor' ); ?></h3>
                        <ul class="presshub-error-summary-list"></ul>
                    </div>

                    <?php if ( count( $groups ) > 1 ) : ?>
                        <nav class="presshub-on-this-page" aria-label="<?php echo esc_attr__( 'On this page', 'presshub-ai-editor' ); ?>">
                            <span class="presshub-on-this-page-label"><?php echo esc_html__( 'On this page:', 'presshub-ai-editor' ); ?></span>
                            <?php foreach ( $groups as $anchor => $group_label ) : ?>
                                <a href="#<?php echo esc_attr( $anchor ); ?>" class="presshub-group-link"><?php echo esc_html( $group_label ); ?></a>
                            <?php endforeach; ?>
                        </nav>
                    <?php endif; ?>

                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="presshub-ai-settings-form" novalidate class="presshub-settings-section-form" data-section="<?php echo esc_attr( $section ); ?>">
                        <?php
                        // #309 (E2): without JavaScript the form saves this section only,
                        // through the same path as the AJAX Save (never options.php, which
                        // would save the whole option group and reset other sections).
                        ?>
                        <input type="hidden" name="action" value="<?php echo esc_attr( PressHub_Settings_Sections::POST_ACTION ); ?>" />
                        <input type="hidden" name="presshub_settings_section" value="<?php echo esc_attr( $section ); ?>" />
                        <?php wp_nonce_field( PressHub_Settings_Sections::post_nonce( $section ), '_wpnonce', true ); ?>
                        <div id="presshub-tab-pane-<?php echo esc_attr( $section ); ?>" class="presshub-tab-pane presshub-settings-section" data-section="<?php echo esc_attr( $section ); ?>">
                            <?php $this->render_section( $section ); ?>
                        </div>

                        <div id="presshub-sticky-save-bar" class="presshub-sticky-save-bar presshub-settings-savebar" data-active-tab="<?php echo esc_attr( $section ); ?>" role="region" aria-label="<?php echo esc_attr__( 'Save changes', 'presshub-ai-editor' ); ?>">
                            <button type="submit" id="presshub-sticky-save-btn" class="button button-primary presshub-sticky-save-btn">
                                <?php echo esc_html( sprintf( /* translators: %s: section name */ __( 'Save %s', 'presshub-ai-editor' ), $label ) ); ?>
                            </button>
                            <span id="presshub-sticky-save-spinner" class="spinner presshub-sticky-save-spinner"></span>
                            <span id="presshub-sticky-unsaved-badge" class="presshub-sticky-unsaved-badge" role="status" aria-live="polite" hidden></span>
                            <span id="presshub-sticky-status-msg" class="presshub-sticky-status-msg" role="status" aria-live="polite"></span>
                        </div>
                    </form>
                    <?php if ( 'site-system' === $section ) { $this->render_transfer_forms(); } ?>
                </div>
            </div>

            <?php
            if ( 'connections' === $section ) {
                $this->render_provider_modal();
            }
            if ( 'daily-briefing' === $section ) {
                $this->render_source_modal();
                $this->render_bulk_sources_modal();
            }
            ?>
        </div>
        <?php
    }

    /**
     * The section list: a search box, one plain link per section (the current
     * one carries aria-current="page") and, on narrow screens, a <select>.
     */
    public function render_section_nav( string $current ) {
        $visible = PressHub_Settings_Sections::visible();
        ?>
        <nav class="presshub-settings-nav" id="presshub-settings-nav" aria-label="<?php echo esc_attr__( 'Settings sections', 'presshub-ai-editor' ); ?>">
            <div class="presshub-settings-search" role="search">
                <label for="presshub-settings-search-input" class="screen-reader-text"><?php echo esc_html__( 'Search settings', 'presshub-ai-editor' ); ?></label>
                <input type="search" id="presshub-settings-search-input" class="presshub-no-dirty" autocomplete="off" placeholder="<?php echo esc_attr__( 'Search settings…', 'presshub-ai-editor' ); ?>" role="combobox" aria-expanded="false" aria-controls="presshub-settings-search-results" aria-autocomplete="list" aria-describedby="presshub-settings-search-help" />
                <p id="presshub-settings-search-help" class="screen-reader-text"><?php echo esc_html__( 'Type a setting name, its help text or an old name.', 'presshub-ai-editor' ); ?></p>
                <ul id="presshub-settings-search-results" class="presshub-settings-search-results" role="listbox" hidden></ul>
                <span id="presshub-settings-search-status" class="screen-reader-text" role="status" aria-live="polite"></span>
            </div>
            <div class="presshub-settings-nav-select-wrap">
                <label for="presshub-settings-section-select"><?php echo esc_html__( 'Section', 'presshub-ai-editor' ); ?></label>
                <select id="presshub-settings-section-select" class="presshub-settings-nav-select presshub-no-dirty">
                    <?php foreach ( $visible as $slug ) : ?>
                        <option value="<?php echo esc_attr( PressHub_Settings_Sections::url( $slug ) ); ?>"<?php echo $slug === $current ? ' selected="selected"' : ''; ?>><?php echo esc_html( PressHub_Settings_Sections::label( $slug ) ); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <ul class="presshub-settings-nav-list">
                <?php foreach ( $visible as $slug ) : ?>
                    <li>
                        <a href="<?php echo esc_attr( PressHub_Settings_Sections::url( $slug ) ); ?>" class="presshub-settings-nav-link<?php echo $slug === $current ? ' is-current' : ''; ?>" data-section="<?php echo esc_attr( $slug ); ?>"<?php echo $slug === $current ? ' aria-current="page"' : ''; ?>><?php echo esc_html( PressHub_Settings_Sections::label( $slug ) ); ?></a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </nav>
        <?php
    }

    /**
     * One "What's new in settings" panel for the whole page, until the
     * user dismisses it (remembered per user, #246).
     */
    public function render_whats_new_panel() {
        if ( ! class_exists( 'PressHub_Settings_Registry' ) ) {
            return;
        }
        $payload = PressHub_Settings_Registry::search_payload();
        if ( ! empty( $payload['whats_new_dismissed'] ) ) {
            return;
        }
        ?>
        <div class="notice notice-info is-dismissible presshub-whats-new" id="presshub-whats-new">
            <h2 class="presshub-whats-new-title"><?php echo esc_html__( "What's new in settings", 'presshub-ai-editor' ); ?></h2>
            <ul class="presshub-whats-new-list">
                <?php foreach ( (array) $payload['whats_new'] as $item ) : ?>
                    <li><?php echo esc_html( (string) $item ); ?></li>
                <?php endforeach; ?>
            </ul>
            <p><a href="#presshub-settings-search-input" class="presshub-whats-new-search"><?php echo esc_html__( 'Search for a setting', 'presshub-ai-editor' ); ?></a></p>
        </div>
        <?php
    }

    /** Opens a group: a heading the "On this page" bar links to. */
    private function group_start( string $id, string $title, string $intro = '' ) {
        echo '<section id="' . esc_attr( $id ) . '" class="presshub-settings-group" aria-labelledby="' . esc_attr( $id . '-title' ) . '">';
        echo '<h3 id="' . esc_attr( $id . '-title' ) . '" class="presshub-settings-group-title">' . esc_html( $title ) . '</h3>';
        if ( '' !== $intro ) {
            echo '<p class="description presshub-settings-group-intro">' . esc_html( $intro ) . '</p>';
        }
    }

    private function group_end() {
        echo '</section>';
    }

    /** Renders one section's groups; only that section's fields reach the page. */
    public function render_section( string $section ) {
        $method = 'render_section_' . str_replace( '-', '_', $section );
        if ( method_exists( $this, $method ) ) {
            $this->{$method}();
        }
    }

    /** The Social settings renderer, or null when the Social module is not loaded. */
    private function social_render() {
        if ( ! class_exists( 'PressHub_Social_Settings_Render' ) ) {
            $file = __DIR__ . '/class-social-settings-render.php';
            if ( file_exists( $file ) ) {
                require_once $file;
            }
        }
        return class_exists( 'PressHub_Social_Settings_Render' ) ? new PressHub_Social_Settings_Render() : null;
    }

    // ------------------------------------------------------------------
    // Sections (#246).
    // ------------------------------------------------------------------

    public function render_section_connections() {
        $groups = PressHub_Settings_Sections::visible_groups( 'connections' );
        $social = $this->social_render();

        // #247: what stops PressHub from working, from stored data only.
        echo PressHub_Setup_Check::render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.

        $this->group_start( 'ai-providers', $groups['ai-providers'], __( 'The AI services PressHub writes with. Test checks one provider and keeps the result until the next test.', 'presshub-ai-editor' ) );
        $this->render_providers_grid();
        // #237: no separate speech key; speech uses the provider chosen in AI models.
        $this->group_end();

        $this->group_start( 'press-inbox', $groups['press-inbox'], __( 'The mailbox press releases are read from. Folders, allowed senders and limits are in Daily Briefing.', 'presshub-ai-editor' ) );
        ?>
        <table class="form-table" role="presentation">
            <tbody>
                <?php $this->render_press_inbox_login_rows(); ?>
            </tbody>
        </table>
        <?php
        $this->group_end();

        if ( isset( $groups['approval-mailbox'] ) ) {
            $this->group_start( 'approval-mailbox', $groups['approval-mailbox'], __( 'The separate mailbox that approval-reply emails are read from. Reading is switched on in Daily Briefing → Research articles; never shared with the Press inbox.', 'presshub-ai-editor' ) );
            ?>
            <table class="form-table" role="presentation">
                <tbody>
                    <?php $this->render_approval_mailbox_login_rows(); ?>
                </tbody>
            </table>
            <?php
            $this->group_end();
        }

        if ( isset( $groups['academic-search'] ) ) {
            $this->group_start( 'academic-search', $groups['academic-search'], __( 'The scholarly search service the Research Orchestrator uses for academic papers. OpenAlex and Crossref share the contact email for their polite pool. Loading Connections makes no request; Test uses the saved settings.', 'presshub-ai-editor' ) );
            ?>
            <table class="form-table" role="presentation">
                <tbody>
                    <?php $this->render_academic_search_login_rows(); ?>
                </tbody>
            </table>
            <?php
            $this->group_end();
        }

        if ( $social && isset( $groups['social-accounts'] ) ) {
            $this->group_start( 'social-accounts', $groups['social-accounts'], __( 'Accounts for the platforms that post through their official API.', 'presshub-ai-editor' ) );
            $social->render_settings_sections( 'presshub_social_credentials' );
            $this->group_end();
        }
        if ( $social && isset( $groups['automation-worker'] ) ) {
            $this->group_start( 'automation-worker', $groups['automation-worker'], __( 'The worker on your PC that posts for platforms on the automation engine.', 'presshub-ai-editor' ) );
            $social->render_worker_status();
            $social->render_settings_sections( 'presshub_social_worker' );
            $this->group_end();
        }

        $this->group_start( 'plugin-updates', $groups['plugin-updates'] );
        $this->render_section_with_fields( 'presshub_ai_github', '' );
        $this->group_end();
    }

    public function render_section_ai_models() {
        require_once __DIR__ . '/class-model-tasks.php';
        $groups = PressHub_Settings_Sections::visible_groups( 'ai-models' );
        $this->group_start( PressHub_Model_Tasks::GROUP, $groups[ PressHub_Model_Tasks::GROUP ], __( 'Pick a provider and model for each task. A task on Default uses the default model. Open a row\'s settings for its temperature, max tokens and timeout.', 'presshub-ai-editor' ) );
        echo PressHub_Model_Tasks::render_table(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in render_table().
        $this->group_end();

        $this->group_start( 'flex', $groups['flex'], __( 'Batch and Flex both cost half the Standard price. Batch jobs are usually answered within a few minutes and cover images too. Flex covers only Gemini text models and is often refused when Google is busy. Use either for work that runs in the background. Usage & logs shows what they saved.', 'presshub-ai-editor' ) );
        $this->render_gemini_flex_fields();
        require_once __DIR__ . '/class-gemini-batch-probe.php';
        echo PressHub_AI_Gemini_Batch_Probe::render_panel(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in render_panel().
        $this->group_end();
    }

    /** Settings → AI models → Lower-cost Gemini (Flex), 2.92.0. */
    private function render_gemini_flex_fields() {
        $tasks         = PressHub_Model_Tasks::flex_tasks();
        $enabled       = PressHub_AI_Settings_Storage::get_gemini_flex_tasks();
        $wait          = PressHub_AI_Settings_Storage::get_gemini_flex_wait();
        $batch_tasks   = PressHub_Model_Tasks::batch_tasks();
        $batch_enabled = PressHub_AI_Settings_Storage::get_gemini_batch_tasks();
        $batch_wait    = PressHub_AI_Settings_Storage::get_gemini_batch_wait();
        ?>
                        <table class="form-table" role="presentation">
                            <tbody>
                                <tr>
                                    <th scope="row"><?php echo esc_html__( 'Tasks on Gemini Batch', 'presshub-ai-editor' ); ?></th>
                                    <td>
                                        <input type="hidden" name="presshub_ai_gemini_batch_tasks[]" value="" />
                                        <fieldset>
                                            <legend class="screen-reader-text"><?php echo esc_html__( 'Tasks on Gemini Batch', 'presshub-ai-editor' ); ?></legend>
                                            <?php foreach ( $batch_tasks as $id => $label ) : ?>
                                                <label>
                                                    <input type="checkbox" name="presshub_ai_gemini_batch_tasks[]" id="<?php echo esc_attr( 'presshub_ai_gemini_batch_tasks_' . $id ); ?>" value="<?php echo esc_attr( $id ); ?>" <?php checked( in_array( $id, $batch_enabled, true ) ); ?> />
                                                    <?php echo esc_html( $label ); ?>
                                                </label><br />
                                            <?php endforeach; ?>
                                        </fieldset>
                                        <p class="description"><?php echo esc_html__( 'Gemini calls of these tasks run as Batch jobs: half the price, usually answered in a few minutes, and it covers images too. Speech sends the voice lines of a podcast edition, or of a short, together as one job, and that step resumes when the job ends. When no answer comes within the Batch wait, the job is cancelled and the call is sent again at the normal price. A task on Batch does not also try Flex. Calls made while you wait on screen always use the normal price. Default: none.', 'presshub-ai-editor' ); ?></p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="presshub_ai_gemini_batch_wait"><?php echo esc_html__( 'Batch wait (s)', 'presshub-ai-editor' ); ?></label></th>
                                    <td>
                                        <input type="number" min="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::GEMINI_BATCH_WAIT_MIN ); ?>" max="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::GEMINI_BATCH_WAIT_MAX ); ?>" step="1" name="presshub_ai_gemini_batch_wait" id="presshub_ai_gemini_batch_wait" value="<?php echo esc_attr( (string) $batch_wait ); ?>" class="small-text" />
                                        <p class="description"><?php echo esc_html__( 'Seconds a Batch call waits for its answer before the job is cancelled and the call is sent again at the normal price (60 to 3,600). Default: 900 (15 minutes).', 'presshub-ai-editor' ); ?></p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><?php echo esc_html__( 'Tasks on Gemini Flex', 'presshub-ai-editor' ); ?></th>
                                    <td>
                                        <input type="hidden" name="presshub_ai_gemini_flex_tasks[]" value="" />
                                        <fieldset>
                                            <legend class="screen-reader-text"><?php echo esc_html__( 'Tasks on Gemini Flex', 'presshub-ai-editor' ); ?></legend>
                                            <?php foreach ( $tasks as $id => $label ) : ?>
                                                <label>
                                                    <input type="checkbox" name="presshub_ai_gemini_flex_tasks[]" id="<?php echo esc_attr( 'presshub_ai_gemini_flex_tasks_' . $id ); ?>" value="<?php echo esc_attr( $id ); ?>" <?php checked( in_array( $id, $enabled, true ) ); ?> />
                                                    <?php echo esc_html( $label ); ?>
                                                </label><br />
                                            <?php endforeach; ?>
                                        </fieldset>
                                        <p class="description"><?php echo esc_html__( 'Gemini calls of these tasks ask for the Flex tier. When Google is busy, or no answer comes within the wait below, the call is sent again at the normal price. Co-author and Copilot answer you on screen, so they are better left off. Default: none.', 'presshub-ai-editor' ); ?></p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="presshub_ai_gemini_flex_wait"><?php echo esc_html__( 'Flex wait (s)', 'presshub-ai-editor' ); ?></label></th>
                                    <td>
                                        <input type="number" min="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::GEMINI_FLEX_WAIT_MIN ); ?>" max="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::GEMINI_FLEX_WAIT_MAX ); ?>" step="1" name="presshub_ai_gemini_flex_wait" id="presshub_ai_gemini_flex_wait" value="<?php echo esc_attr( (string) $wait ); ?>" class="small-text" />
                                        <p class="description"><?php echo esc_html__( 'Seconds a Flex call waits for an answer before it is sent again at the normal price (30 to 1,800). A call given up on may still be billed by Google at the Flex price. Default: 960 (16 minutes).', 'presshub-ai-editor' ); ?></p>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
        <?php
    }

    /** The read-only "Model: …" line of a feature (#236). */
    private function model_line( string $task ): string {
        require_once __DIR__ . '/class-model-tasks.php';
        return PressHub_Model_Tasks::feature_line( $task );
    }

    public function render_section_writing_qa() {
        $groups = PressHub_Settings_Sections::visible_groups( 'writing-qa' );
        $this->group_start( 'drafting', $groups['drafting'], __( 'How the Co-author drafts and reviews articles in the editor.', 'presshub-ai-editor' ) );
        ?>

                        <table class="form-table" role="presentation">
                            <tbody>
                                <tr>
                                    <th scope="row"><?php echo esc_html__( 'Model', 'presshub-ai-editor' ); ?></th>
                                    <td><?php echo $this->model_line( 'coauthor' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in feature_line(). ?></td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="presshub_ai_coauthor_max_source_chars"><?php echo esc_html__( 'Max Source Material Characters', 'presshub-ai-editor' ); ?></label></th>
                                    <td>
                                        <?php $cur_max_chars = PressHub_AI_Settings_Storage::get_coauthor_max_source_chars(); ?>
                                        <input type="number" min="1000" max="1000000" step="1000" name="presshub_ai_coauthor_max_source_chars" id="presshub_ai_coauthor_max_source_chars" value="<?php echo esc_attr( (string) $cur_max_chars ); ?>" class="regular-text" />
                                        <p class="description"><?php echo esc_html__( 'Maximum character limit allowed for pasted source material and research notes (1,000 – 1,000,000). Default 200,000 characters.', 'presshub-ai-editor' ); ?></p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><?php echo esc_html__( 'Source Processing', 'presshub-ai-editor' ); ?></th>
                                    <td>
                                        <?php $this->render_fetch_urls_field(); ?>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
        <?php
        $this->group_end();

        $this->group_start( 'qa-gate', $groups['qa-gate'] );
        ?>

                        <p><?php echo esc_html__( 'Before a post is published, one AI review checks it three ways: editorial quality, legal risk and SEO. Each check has its own threshold. A failed editorial check holds the post in Pending Review; what a failed legal or SEO check does is set below. Every review is saved under PressHub → QA reviews.', 'presshub-ai-editor' ); ?></p>
                        <table class="form-table" role="presentation">
                            <tbody>
                                <tr>
                                    <th scope="row"><?php echo esc_html__( 'Model', 'presshub-ai-editor' ); ?></th>
                                    <td><?php echo $this->model_line( 'qa' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in feature_line(). ?></td>
                                </tr>
                                <tr>
                                    <th scope="row"><?php echo esc_html__( 'Enable QA Review System', 'presshub-ai-editor' ); ?></th>
                                    <td>
                                        <?php $this->render_qa_enabled_field(); ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><?php echo esc_html__( 'Include Daily Briefings', 'presshub-ai-editor' ); ?></th>
                                    <td>
                                        <?php $this->render_qa_include_briefings_field(); ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><?php echo esc_html__( 'Check posts editors publish', 'presshub-ai-editor' ); ?></th>
                                    <td>
                                        <?php $this->render_qa_check_editors_field(); ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><?php echo esc_html__( 'Include Daily Briefing podcasts', 'presshub-ai-editor' ); ?></th>
                                    <td>
                                        <?php $this->render_qa_include_podcasts_field(); ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><?php echo esc_html__( 'Include the Trending roundup', 'presshub-ai-editor' ); ?></th>
                                    <td>
                                        <?php $this->render_qa_include_trending_field(); ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="presshub_ai_qa_min_score"><?php echo esc_html__( 'Minimum editorial score', 'presshub-ai-editor' ); ?></label></th>
                                    <td>
                                        <?php $this->render_qa_min_score_field(); ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="presshub_ai_qa_legal_action"><?php echo esc_html__( 'When the legal check fails', 'presshub-ai-editor' ); ?></label></th>
                                    <td>
                                        <?php $this->render_qa_legal_action_field(); ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="presshub_ai_qa_legal_fail_risk"><?php echo esc_html__( 'Legal risk that fails the check', 'presshub-ai-editor' ); ?></label></th>
                                    <td>
                                        <?php $this->render_qa_legal_fail_risk_field(); ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><?php echo esc_html__( 'Notify Editor on Failures', 'presshub-ai-editor' ); ?></th>
                                    <td>
                                        <?php $this->render_qa_notify_editor_field(); ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="presshub_ai_qa_editor_email"><?php echo esc_html__( 'Editor Notification Email', 'presshub-ai-editor' ); ?></label></th>
                                    <td>
                                        <?php $this->render_qa_editor_email_field(); ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="presshub_ai_gate_release_sweep_max_attempts"><?php echo esc_html__( 'Maximum gate release attempts', 'presshub-ai-editor' ); ?></label></th>
                                    <td>
                                        <?php $this->render_gate_release_sweep_max_attempts_field(); ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="presshub_ai_gate_release_sweep_backoff_min"><?php echo esc_html__( 'Wait between gate release attempts', 'presshub-ai-editor' ); ?></label></th>
                                    <td>
                                        <?php $this->render_gate_release_sweep_backoff_min_field(); ?>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <details class="presshub-settings-advanced" id="qa-gate-advanced">
                            <summary><?php echo esc_html__( 'Advanced: QA prompt', 'presshub-ai-editor' ); ?></summary>
                            <p><?php echo esc_html__( 'Customize the prompt template the QA Review model uses for author articles.', 'presshub-ai-editor' ); ?></p>
                            <?php $this->render_qa_prompt_studio(); ?>
                        </details>
        <?php
        $this->group_end();

        $this->group_start( 'seo', $groups['seo'] );
        ?>

                        <p><?php echo esc_html__( 'Help search engines and readers find your content: describe generated images properly in the Media Library, tag automated posts, and score SEO during the AI editorial review.', 'presshub-ai-editor' ); ?></p>
                        <table class="form-table" role="presentation">
                            <tbody>
                                <tr>
                                    <th scope="row"><?php echo esc_html__( 'AI Image Metadata', 'presshub-ai-editor' ); ?></th>
                                    <td>
                                        <?php $this->render_image_metadata_enabled_field(); ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><?php echo esc_html__( 'Automatic Tags & SEO', 'presshub-ai-editor' ); ?></th>
                                    <td>
                                        <?php $this->render_seo_auto_enabled_field(); ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><?php echo esc_html__( 'Daily Briefing SEO Structure', 'presshub-ai-editor' ); ?></th>
                                    <td>
                                        <?php $this->render_briefing_seo_enhance_enabled_field(); ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="presshub_ai_seo_max_tags"><?php echo esc_html__( 'Maximum Tags per Post', 'presshub-ai-editor' ); ?></label></th>
                                    <td>
                                        <?php $this->render_seo_max_tags_field(); ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><?php echo esc_html__( 'SEO check at the QA gate', 'presshub-ai-editor' ); ?></th>
                                    <td>
                                        <?php $this->render_seo_review_enabled_field(); ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="presshub_ai_qa_seo_action"><?php echo esc_html__( 'When the SEO check fails', 'presshub-ai-editor' ); ?></label></th>
                                    <td>
                                        <?php $this->render_qa_seo_action_field(); ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="presshub_ai_qa_seo_min_score"><?php echo esc_html__( 'Minimum SEO score', 'presshub-ai-editor' ); ?></label></th>
                                    <td>
                                        <?php $this->render_qa_seo_min_score_field(); ?>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
        <?php
        $this->group_end();

        $this->group_start( 'featured-images', $groups['featured-images'], __( 'Featured images are made from the story: one AI call writes an image prompt from the article, a second one draws it.', 'presshub-ai-editor' ) );
        ?>
        <table class="form-table" role="presentation">
                        <tbody>
                            <tr>
                                <th scope="row"><label for="presshub_ai_image_feature_enabled"><?php echo esc_html__( 'Generate featured images', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_image_feature_enabled_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><?php echo esc_html__( 'Model', 'presshub-ai-editor' ); ?></th>
                                <td><?php echo $this->model_line( 'image_prompt' ) . $this->model_line( 'image_generation' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in feature_line(). ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_image_aspect_ratio"><?php echo esc_html__( 'Default Aspect Ratio', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_image_aspect_ratio_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_image_analysis_prompt"><?php echo esc_html__( 'Article Analysis Prompt Template', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_image_analysis_prompt_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><span id="presshub-auto-images-heading"><?php echo esc_html__( 'Automatic images', 'presshub-ai-editor' ); ?></span></th>
                                <td>
                                    <?php $this->render_auto_images_table(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><span id="presshub-image-templates-heading"><?php echo esc_html__( 'Prompt templates', 'presshub-ai-editor' ); ?></span></th>
                                <td>
                                    <?php $this->render_image_prompt_templates_manager(); ?>
                                </td>
                            </tr>
                        </tbody>
                    </table>
        <?php
        $this->group_end();

        $this->group_start( 'presets', $groups['presets'] );
        $presets_url = class_exists( 'PressHub_Admin_Menu' ) ? PressHub_Admin_Menu::url( 'presshub-ai-presets' ) : admin_url( 'admin.php?page=presshub-ai-presets' );
        ?>
        <p><?php echo esc_html__( 'Presets bundle a prompt, model and tone for the Co-Author. They have their own page because each preset is edited on its own.', 'presshub-ai-editor' ); ?></p>
        <p><a class="button" href="<?php echo esc_attr( $presets_url ); ?>"><?php echo esc_html__( 'Open Presets', 'presshub-ai-editor' ); ?></a></p>
        <?php
        $this->group_end();
    }

    public function render_section_daily_briefing() {
        ?>

                    <section id="briefing-schedule" class="presshub-settings-group" aria-labelledby="briefing-schedule-title">
                    <h3 id="briefing-schedule-title" class="presshub-settings-group-title"><?php echo esc_html__( 'Schedule', 'presshub-ai-editor' ); ?></h3>
                    <p class="description"><?php echo esc_html__( 'The morning and noon editions run on their own schedules. Each one harvests first, then generates.', 'presshub-ai-editor' ); ?></p>
                    <div class="presshub-schedule-grid">
                    <div class="presshub-schedule-card">
                    <h4><?php echo esc_html__( 'Morning edition', 'presshub-ai-editor' ); ?></h4>
                    <table class="form-table" role="presentation">
                        <tbody>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_schedule_enabled"><?php echo esc_html__( 'Enable Scheduled Briefing Hub', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_schedule_enabled_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_harvest_time"><?php echo esc_html__( 'Morning Harvest Time', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_harvest_time_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_generation_time"><?php echo esc_html__( 'Generation Trigger Time', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_generation_time_field(); ?>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    </div>
                    <div class="presshub-schedule-card">
                    <h4><?php echo esc_html__( 'Noon edition', 'presshub-ai-editor' ); ?></h4>
                    <table class="form-table" role="presentation">
                        <tbody>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_noon_schedule_enabled"><?php echo esc_html__( 'Enable Noon Briefing Schedule', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_noon_schedule_enabled_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_noon_harvest_time"><?php echo esc_html__( 'Noon Harvest Time', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_noon_harvest_time_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_noon_generation_time"><?php echo esc_html__( 'Noon Generation Time', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_noon_generation_time_field(); ?>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    </div>
                    </div>
                    </section>

                    <section id="briefing-sources" class="presshub-settings-group" aria-labelledby="briefing-sources-title">
                    <h3 id="briefing-sources-title" class="presshub-settings-group-title"><?php echo esc_html__( 'Sources & harvesting', 'presshub-ai-editor' ); ?></h3>
                    <table class="form-table" role="presentation">
                        <tbody>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_sources"><?php echo esc_html__( 'News Source URLs', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_sources_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_harvest_time_budget"><?php echo esc_html__( 'Harvest Execution Time Budget (seconds)', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_harvest_time_budget_field(); ?>
                                </td>
                            </tr>
                            <?php $this->render_dossier_rows(); ?>
                            <?php $this->render_social_sources_summary_row(); ?>
                            <?php $this->render_press_inbox_rows(); ?>
                        </tbody>
                    </table>
                    </section>

                    <section id="briefing-text" class="presshub-settings-group" aria-labelledby="briefing-text-title">
                    <h3 id="briefing-text-title" class="presshub-settings-group-title"><?php echo esc_html__( 'Text story', 'presshub-ai-editor' ); ?></h3>
                    <table class="form-table" role="presentation">
                        <tbody>
                            <tr>
                                <th scope="row"><label for="presshub_ai_curation_max_articles"><?php echo esc_html__( 'Maximum Articles Sent to Curation LLM', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_curation_max_articles_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_curation_max_chars_per_article"><?php echo esc_html__( 'Maximum Characters per Article (Curation)', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_curation_max_chars_per_article_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_text_preset"><?php echo esc_html__( 'Text Instruction Preset', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_text_preset_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_text_prompt"><?php echo esc_html__( 'Curator System Prompt', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_text_prompt_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_qa_briefing_prompt"><?php echo esc_html__( 'Briefing QA review prompt', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_qa_briefing_prompt_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><?php echo esc_html__( 'AI QA Review Gate', 'presshub-ai-editor' ); ?></th>
                                <td>
                                    <?php $this->render_briefing_qa_gate_notice(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><?php echo esc_html__( 'Model', 'presshub-ai-editor' ); ?></th>
                                <td><?php echo $this->model_line( 'briefing_text' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in feature_line(). ?></td>
                            </tr>
                        </tbody>
                    </table>
                    </section>

                    <section id="briefing-podcast" class="presshub-settings-group" aria-labelledby="briefing-podcast-title">
                    <h3 id="briefing-podcast-title" class="presshub-settings-group-title"><?php echo esc_html__( 'Podcast script', 'presshub-ai-editor' ); ?></h3>
                    <table class="form-table" role="presentation">
                        <tbody>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_target_duration"><?php echo esc_html__( 'Target Podcast Duration', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_target_duration_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_host_count"><?php echo esc_html__( 'Podcast Presenters Count', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_host_count_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_podcast_preset"><?php echo esc_html__( 'Podcast dialogue preset', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_podcast_preset_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_podcast_style"><?php echo esc_html__( 'Active Dialogue Style', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_podcast_style_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><?php echo esc_html__( 'Model', 'presshub-ai-editor' ); ?></th>
                                <td><?php echo $this->model_line( 'briefing_podcast' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in feature_line(). ?></td>
                            </tr>
                        </tbody>
                    </table>
                    <?php $this->render_briefing_prompt_studio(); ?>
                    </section>

                    <section id="briefing-voices" class="presshub-settings-group" aria-labelledby="briefing-voices-title">
                    <h3 id="briefing-voices-title" class="presshub-settings-group-title"><?php echo esc_html__( 'Voices & audio', 'presshub-ai-editor' ); ?></h3>
                    <table class="form-table" role="presentation">
                        <tbody>
                            <?php
                            $cur_payload_mode = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_tts_payload_mode() : 'structured';
                            $sys_inactive     = in_array( $cur_payload_mode, [ 'structured', 'legacy' ], true );
                            $speed_inactive   = ( 'legacy' === $cur_payload_mode );
                            $pitch_inactive   = ( 'legacy' === $cur_payload_mode );
                            ?>
                            <tr>
                                <th scope="row"><?php echo esc_html__( 'Model', 'presshub-ai-editor' ); ?></th>
                                <td><?php echo $this->model_line( 'speech' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in feature_line(). ?></td>
                            </tr>
                            <?php $cur_host_count = PressHub_AI_Settings_Storage::get_briefing_host_count(); ?>
                            <tr id="presshub-host-female-row">
                                <th scope="row"><label for="presshub_ai_briefing_host_female"><?php echo esc_html__( 'Presenter 1 Name', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_host_female_field(); ?>
                                </td>
                            </tr>
                            <tr id="presshub-host-male-row" class="<?php echo ( $cur_host_count >= 2 ) ? '' : ' presshub-is-hidden'; ?>">
                                <th scope="row"><label for="presshub_ai_briefing_host_male"><?php echo esc_html__( 'Presenter 2 Name', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_host_male_field(); ?>
                                </td>
                            </tr>
                            <tr id="presshub-host-tertiary-row" class="<?php echo ( $cur_host_count >= 3 ) ? '' : ' presshub-is-hidden'; ?>">
                                <th scope="row"><label for="presshub_ai_briefing_host_tertiary"><?php echo esc_html__( 'Presenter 3 Name', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_host_tertiary_field(); ?>
                                </td>
                            </tr>
                            <tr id="presshub-voice-female-row">
                                <th scope="row"><label for="presshub_ai_briefing_voice_female"><?php echo esc_html__( 'Presenter 1 Voice (TTS)', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_voice_female_field(); ?>
                                </td>
                            </tr>
                            <tr id="presshub-voice-male-row" class="<?php echo ( $cur_host_count >= 2 ) ? '' : ' presshub-is-hidden'; ?>">
                                <th scope="row"><label for="presshub_ai_briefing_voice_male"><?php echo esc_html__( 'Presenter 2 Voice (TTS)', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_voice_male_field(); ?>
                                </td>
                            </tr>
                            <tr id="presshub-voice-tertiary-row" class="<?php echo ( $cur_host_count >= 3 ) ? '' : ' presshub-is-hidden'; ?>">
                                <th scope="row"><label for="presshub_ai_briefing_voice_tertiary"><?php echo esc_html__( 'Presenter 3 Voice (TTS)', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_voice_tertiary_field(); ?>
                                </td>
                            </tr>
                            <tr id="presshub-voice-speed-row" class="<?php echo $speed_inactive ? 'presshub-setting-inactive' : ''; ?>">
                                <th scope="row"><label for="presshub_ai_briefing_voice_speed"><?php echo esc_html__( 'Speaking Rate / Speed', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <div class="presshub-inactive-mode-badge<?php echo $speed_inactive ? '' : ' presshub-is-hidden'; ?>">
                                        <span class="ph-color-646970 ph-font-size-16px ph-width-16px ph-height-16px ph-vertical-align-text-bottom dashicons dashicons-info"></span>
                                        <?php echo esc_html__( 'Not used in Legacy mode (Legacy mode only prepends plain text instructions before the script).', 'presshub-ai-editor' ); ?>
                                    </div>
                                    <?php $this->render_briefing_voice_speed_field(); ?>
                                </td>
                            </tr>
                            <tr id="presshub-voice-pitch-row" class="<?php echo $pitch_inactive ? 'presshub-setting-inactive' : ''; ?>">
                                <th scope="row"><label for="presshub_ai_briefing_voice_pitch"><?php echo esc_html__( 'Voice Pitch Tuning', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <div class="presshub-inactive-mode-badge<?php echo $pitch_inactive ? '' : ' presshub-is-hidden'; ?>">
                                        <span class="ph-color-646970 ph-font-size-16px ph-width-16px ph-height-16px ph-vertical-align-text-bottom dashicons dashicons-info"></span>
                                        <?php echo esc_html__( 'Not used in Legacy mode (Legacy mode only prepends plain text instructions before the script).', 'presshub-ai-editor' ); ?>
                                    </div>
                                    <?php $this->render_briefing_voice_pitch_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_tts_style"><?php echo esc_html__( 'Speaking Delivery Style (logosAI)', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_tts_style_field(); ?>
                                </td>
                            </tr>
                            <tr id="presshub-custom-tts-style-row" class="<?php echo ( get_option( 'presshub_ai_briefing_tts_style', 'formal' ) === 'custom' ) ? '' : ' presshub-is-hidden'; ?>">
                                <th scope="row"><label for="presshub_ai_briefing_tts_custom_style"><?php echo esc_html__( 'Custom Speaking Style Prompt', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_tts_custom_style_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_tts_request_mode"><?php echo esc_html__( 'Speech requests per episode', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_tts_request_mode_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_tts_request_max_chars"><?php echo esc_html__( 'Longest joined speech request (characters)', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_tts_request_max_chars_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_tts_pronunciations"><?php echo esc_html__( 'Pronunciation list', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_tts_pronunciations_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_tts_turn_pause_ms"><?php echo esc_html__( 'Turn Pause Duration (ms)', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_tts_turn_pause_ms_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_tts_topic_pause_ms"><?php echo esc_html__( 'Topic Transition Pause (ms)', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_tts_topic_pause_ms_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_audio_split_by_topic"><?php echo esc_html__( 'Split Audio Synthesis by Topic', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_audio_split_by_topic_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_audio_intro_sfx"><?php echo esc_html__( 'Podcast Intro SFX', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_audio_intro_sfx_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_audio_transition_sfx"><?php echo esc_html__( 'Topic Transition SFX', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_audio_transition_sfx_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_audio_outro_sfx"><?php echo esc_html__( 'Podcast Outro SFX', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_audio_outro_sfx_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_podcast_mp3_enabled"><?php echo esc_html__( 'Podcast MP3 files', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_switch_field( 'presshub_ai_podcast_mp3_enabled', __( 'Convert each podcast episode to MP3', 'presshub-ai-editor' ), __( 'The worker on your PC converts each new WAV episode to a much smaller MP3, and the post plays the MP3. The WAV is deleted a day later. Default: on.', 'presshub-ai-editor' ) ); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_podcast_mp3_bitrate"><?php echo esc_html__( 'Podcast MP3 bitrate', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_podcast_mp3_bitrate_field(); ?>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <details class="presshub-group-advanced" id="briefing-voices-advanced">
                    <summary><?php echo esc_html__( 'Advanced: speech payload, throttling and retries', 'presshub-ai-editor' ); ?></summary>
                    <table class="form-table" role="presentation">
                        <tbody>
                            <tr id="presshub-tts-payload-mode-row">
                                <th scope="row"><label for="presshub_ai_briefing_tts_payload_mode"><?php echo esc_html__( 'Gemini Speech Payload Structure', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_tts_payload_mode_field(); ?>
                                </td>
                            </tr>
                            <tr id="presshub-tts-system-instruction-row" class="<?php echo $sys_inactive ? 'presshub-setting-inactive' : ''; ?>">
                                <th scope="row"><label for="presshub_ai_briefing_tts_system_instruction"><?php echo esc_html__( 'Gemini Speech System Instruction', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <div class="presshub-inactive-mode-badge<?php echo $sys_inactive ? '' : ' presshub-is-hidden'; ?>">
                                        <span class="ph-color-646970 ph-font-size-16px ph-width-16px ph-height-16px ph-vertical-align-text-bottom dashicons dashicons-info"></span>
                                        <strong><?php echo esc_html__( 'Not used by Official Gemini 3.8 TTS REST Standard:', 'presshub-ai-editor' ); ?></strong>
                                        <?php echo esc_html__( 'Google\'s official Gemini 3.8 TTS specification controls tone, speed, and pitch directly via turn-level speech_metadata.style without top-level system instructions. To pass a top-level system instruction directive, select "Hybrid / System Instruction Override" above.', 'presshub-ai-editor' ); ?>
                                    </div>
                                    <?php $this->render_briefing_tts_system_instruction_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_tts_request_delay_ms"><?php echo esc_html__( 'Inter-Turn Throttle Delay (ms)', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_tts_request_delay_ms_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_tts_max_retries"><?php echo esc_html__( 'Speech API Max Retries (429/5xx)', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_tts_max_retries_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_tts_retry_backoff_ms"><?php echo esc_html__( 'Speech API Retry Backoff (ms)', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_tts_retry_backoff_ms_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_tts_requests_per_minute"><?php echo esc_html__( 'Speech API Requests per Minute', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_tts_requests_per_minute_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_tts_max_retry_wait_ms"><?php echo esc_html__( 'Speech API Max Retry Wait (ms)', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_tts_max_retry_wait_ms_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_tts_cron_retry_delay_min"><?php echo esc_html__( 'Scheduled Synthesis Retry Delay (min)', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_tts_cron_retry_delay_min_field(); ?>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <?php $this->render_gemini_tts_tester(); ?>
                    </details>
                    </section>

                    <section id="briefing-languages" class="presshub-settings-group" aria-labelledby="briefing-languages-title">
                    <h3 id="briefing-languages-title" class="presshub-settings-group-title"><?php echo esc_html__( 'Other languages', 'presshub-ai-editor' ); ?></h3>
                    <p class="description"><?php echo esc_html__( 'After each edition\'s Greek podcast is voiced, PressHub can translate its script and voice it in English and Turkish. These versions are not published on the site: they go to YouTube as their own episodes, each in its own playlist (Shorts, YouTube). Each language takes one translation call and about as long to voice as the Greek episode.', 'presshub-ai-editor' ); ?></p>
                    <table class="form-table" role="presentation">
                        <tbody>
                            <tr>
                                <th scope="row"><?php echo esc_html__( 'Podcast languages', 'presshub-ai-editor' ); ?></th>
                                <td>
                                    <?php $this->render_briefing_podcast_languages_field(); ?>
                                </td>
                            </tr>
                            <?php foreach ( PressHub_AI_Podcast_Translations::LANGUAGES as $lang => $info ) : ?>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_podcast_language_notes_<?php echo esc_attr( $lang ); ?>"><?php echo esc_html( sprintf( /* translators: %s: language name */ __( '%s translator\'s notes', 'presshub-ai-editor' ), $info['name'] ) ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_podcast_language_notes_field( $lang ); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><?php echo esc_html( sprintf( /* translators: %s: language name */ __( '%s voices', 'presshub-ai-editor' ), $info['name'] ) ); ?></th>
                                <td>
                                    <?php $this->render_briefing_podcast_language_voices_field( $lang ); ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    </section>

                    <section id="briefing-publishing" class="presshub-settings-group" aria-labelledby="briefing-publishing-title">
                    <h3 id="briefing-publishing-title" class="presshub-settings-group-title"><?php echo esc_html__( 'Publishing', 'presshub-ai-editor' ); ?></h3>
                    <table class="form-table" role="presentation">
                        <tbody>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_text_category"><?php echo esc_html__( 'Text Briefing Category', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_text_category_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_text_status"><?php echo esc_html__( 'Text Post Status', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_text_status_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_text_title_prefix"><?php echo esc_html__( 'Text Story Title Prefix', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_text_title_prefix_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_text_title_date_format"><?php echo esc_html__( 'Text Story Title Date Format', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_text_title_date_format_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_noon_text_title_prefix"><?php echo esc_html__( 'Noon Text Story Title Prefix', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_noon_text_title_prefix_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_podcast_category"><?php echo esc_html__( 'Podcast Category', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_podcast_category_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_podcast_status"><?php echo esc_html__( 'Podcast Post Status', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_podcast_status_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_podcast_show_notes_enabled"><?php echo esc_html__( 'Podcast show notes', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_switch_field( 'presshub_ai_podcast_show_notes_enabled', __( 'Add show notes under each podcast post', 'presshub-ai-editor' ), __( 'Chapter times, a link to the written brief and its sources. Default: on.', 'presshub-ai-editor' ) ); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_podcast_lead_enabled"><?php echo esc_html__( 'Podcast lead story text', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_switch_field( 'presshub_ai_podcast_lead_enabled', __( 'Open each podcast post with the top story', 'presshub-ai-editor' ), __( 'A short paragraph from the published written brief, also shown on the home page card. Default: on.', 'presshub-ai-editor' ) ); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_podcast_title_prefix"><?php echo esc_html__( 'Morning Podcast Title Prefix', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_podcast_title_prefix_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_noon_podcast_title_prefix"><?php echo esc_html__( 'Noon Podcast Title Prefix', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_noon_podcast_title_prefix_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_featured_image_ids_morning"><?php echo esc_html__( 'Morning Featured Image Pool', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_featured_image_ids_morning_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_featured_image_ids_noon"><?php echo esc_html__( 'Noon Featured Image Pool', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_featured_image_ids_noon_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_featured_image_source"><?php echo esc_html__( 'Text Briefing Featured Image Source', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_featured_image_source_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_podcast_featured_image_source"><?php echo esc_html__( 'Podcast Featured Image Source', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_podcast_featured_image_source_field(); ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><?php echo esc_html__( 'Image templates', 'presshub-ai-editor' ); ?></th>
                                <td><?php echo $this->auto_image_templates_line( [ 'briefing_morning', 'briefing_noon', 'podcast_morning', 'podcast_noon' ], __( 'Used when the image source above is Automatic AI Image Generation.', 'presshub-ai-editor' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper. ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_briefing_podcast_include_text"><?php echo esc_html__( 'Include Transcript in Podcast Post', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <?php $this->render_briefing_podcast_include_text_field(); ?>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    </section>

                    <section id="briefing-research" class="presshub-settings-group" aria-labelledby="briefing-research-title">
                    <h3 id="briefing-research-title" class="presshub-settings-group-title"><?php echo esc_html__( 'Research articles', 'presshub-ai-editor' ); ?></h3>
                    <p class="description"><?php echo esc_html__( 'The settings for the daily research articles: the enable switch, schedule fallback, web search, topic choice, category, article length, the single-writer article prompt and the AI journalist team. When switched on, a daily run starts after the morning briefing and podcast (or after the fallback grace below); otherwise press Run now on the Daily Briefing Hub. Team articles wait for the Approval Editor; single-writer articles follow the target status when the team is off.', 'presshub-ai-editor' ); ?></p>
                    <table class="form-table" role="presentation">
                        <tbody>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_articles_enabled"><?php echo esc_html__( 'Enable daily research articles', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_switch_field( 'presshub_ai_research_articles_enabled', __( 'Enable daily research articles', 'presshub-ai-editor' ), __( 'Master switch for the automatic daily research article run after the morning briefing and podcast. When off, nothing starts automatically; Run now on the Daily Briefing Hub still works. Default: off.', 'presshub-ai-editor' ) ); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_trigger_fallback_min"><?php echo esc_html__( 'Run without the podcast after (minutes)', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_trigger_fallback_min_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_search_mode"><?php echo esc_html__( 'Web search provider', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_search_mode_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_search_languages"><?php echo esc_html__( 'Preferred web search languages', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_search_languages_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_extra_search_languages"><?php echo esc_html__( 'Encourage other relevant languages', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_extra_search_languages_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_max_queries_per_topic"><?php echo esc_html__( 'Search query guidance per topic', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_max_queries_per_topic_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_max_sources_per_topic"><?php echo esc_html__( 'Source guidance per topic', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_max_sources_per_topic_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_max_sources_per_website"><?php echo esc_html__( 'Source guidance per website', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_max_sources_per_website_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_min_source_languages"><?php echo esc_html__( 'Preferred source languages per topic', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_min_source_languages_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_deepseek_fetch_top"><?php echo esc_html__( 'Full pages fetched per language (DeepSeek Search API only)', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_deepseek_fetch_top_field(); ?></td>
                            </tr>
                            <tr>

                                <th scope="row"><label for="presshub_ai_research_search_routing"><?php echo esc_html__( 'Web search routing', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_search_routing_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_pdf_max_bytes"><?php echo esc_html__( 'Largest PDF read (bytes)', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_pdf_max_bytes_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_pdf_max_pages"><?php echo esc_html__( 'Most PDF pages read', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_pdf_max_pages_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_memory_wait_min"><?php echo esc_html__( 'Wait for memory and social search (minutes)', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_memory_wait_min_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><?php echo esc_html__( 'Ongoing developing stories', 'presshub-ai-editor' ); ?></th>
                                <td><?php $this->render_research_live_enabled_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_live_default_interval_hours"><?php echo esc_html__( 'Default update check interval (hours)', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_live_default_interval_hours_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_live_max_active"><?php echo esc_html__( 'Maximum active ongoing stories', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_live_max_active_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_live_auto_pause_idle_checks"><?php echo esc_html__( 'Auto-pause after idle checks', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_live_auto_pause_idle_checks_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_orchestrator_max_turns_per_article"><?php echo esc_html__( 'Orchestrator turns per article', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_orchestrator_max_turns_per_article_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_orchestrator_max_turns_per_round"><?php echo esc_html__( 'Orchestrator turns per approval round', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_orchestrator_max_turns_per_round_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_max_cost_per_article"><?php echo esc_html__( 'Orchestrator cost limit per article (USD)', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_max_cost_per_article_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_max_cost_per_day"><?php echo esc_html__( 'Orchestrator cost limit per day (USD)', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_max_cost_per_day_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_academic_search_enabled"><?php echo esc_html__( 'Academic search', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_academic_search_enabled_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_articles_count"><?php echo esc_html__( 'Research articles per day (guidance)', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_articles_count_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_articles_dedup_days"><?php echo esc_html__( 'Repeat-window guidance for research topics (days)', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_articles_dedup_days_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_articles_min_words"><?php echo esc_html__( 'Preferred article minimum length (words)', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_articles_min_words_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_articles_max_words"><?php echo esc_html__( 'Preferred article maximum length (words)', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_articles_max_words_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_articles_category"><?php echo esc_html__( 'Research article category', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_articles_category_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_round_max_searches"><?php echo esc_html__( 'Search guidance per approval round', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_round_max_searches_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_round_max_loops"><?php echo esc_html__( 'Maximum revision loops per approval round', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_round_max_loops_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_approvers"><?php echo esc_html__( 'Research approvers', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_approvers_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_articles_stagger_min"><?php echo esc_html__( 'Publish spacing (minutes)', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_articles_stagger_min_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_ai_note_enabled"><?php echo esc_html__( 'AI-assistance note on research articles', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_ai_note_enabled_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_ai_note_template"><?php echo esc_html__( 'AI-assistance note template', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_ai_note_template_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_ai_note_page_id"><?php echo esc_html__( 'AI-use page', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_ai_note_page_id_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_correction_notice_template"><?php echo esc_html__( 'Correction notice template', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_correction_notice_template_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_update_notice_template"><?php echo esc_html__( 'Update notice template', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_update_notice_template_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_topic_prompt"><?php echo esc_html__( 'Topic chooser instructions', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_topic_prompt_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_principles"><?php echo esc_html__( 'Editorial principles', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_principles_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_principles_max_chars"><?php echo esc_html__( 'Principles characters sent to the Orchestrator', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_principles_max_chars_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_principles_review_chars"><?php echo esc_html__( 'Article characters reviewed against the principles', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_principles_review_chars_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_lessons_max_count"><?php echo esc_html__( 'Accepted lessons sent to the Orchestrator', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_lessons_max_count_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_research_lessons_max_chars"><?php echo esc_html__( 'Lesson characters sent to the Orchestrator', 'presshub-ai-editor' ); ?></label></th>
                                <td><?php $this->render_research_lessons_max_chars_field(); ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><?php echo esc_html__( 'Web research model', 'presshub-ai-editor' ); ?></th>

                                <td><?php echo $this->model_line( 'research_search' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in feature_line(). ?></td>
                            </tr>
                            <tr>
                                <th scope="row"><?php echo esc_html__( 'Research writer model', 'presshub-ai-editor' ); ?></th>
                                <td><?php echo $this->model_line( 'research_writer' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in feature_line(). ?></td>
                            </tr>
                        </tbody>
                    </table>
                    <?php $this->render_journalist_team_section(); ?>
                    </section>
        <?php
    }

    /**
     * AI journalist team subsection inside Daily Briefing -> Research articles
     * (#428 revision 4, #430 slice 1): four specialist switches, three work
     * limits and eight editable role prompts. No master switch in this slice.
     */
    public function render_journalist_team_section(): void {
        $S       = 'PressHub_AI_Settings_Storage';
        $prompts = [
            'editor'         => __( 'Editor instructions', 'presshub-ai-editor' ),
            'researcher'     => __( 'Researcher instructions', 'presshub-ai-editor' ),
            'investigator'   => __( 'Investigator instructions', 'presshub-ai-editor' ),
            'writer'         => __( 'Writer instructions', 'presshub-ai-editor' ),
            'fact_checker'   => __( 'Fact-Checker instructions', 'presshub-ai-editor' ),
            'copy_editor'    => __( 'Copy Editor instructions', 'presshub-ai-editor' ),
            'legal_reviewer' => __( 'Legal Reviewer instructions', 'presshub-ai-editor' ),
            'seo_editor'     => __( 'SEO Editor instructions', 'presshub-ai-editor' ),
        ];
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        ?>
            <h4><?php echo esc_html__( 'Research worker roles and approval settings', 'presshub-ai-editor' ); ?></h4>
            <p class="description"><?php echo esc_html__( 'Approval timing, approval mailbox reading, and editable instructions for the eight worker roles that the Research Orchestrator assigns.', 'presshub-ai-editor' ); ?></p>
            <table class="form-table" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row"><label for="presshub_ai_journalist_team_max_human_questions"><?php echo esc_html__( 'Questions to human editors per article (guidance)', 'presshub-ai-editor' ); ?></label></th>
                        <td><?php $this->render_journalist_team_max_human_questions_field(); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="presshub_ai_journalist_team_human_answer_wait_min"><?php echo esc_html__( 'Wait for a human answer', 'presshub-ai-editor' ); ?></label></th>
                        <td><?php $this->render_journalist_team_human_answer_wait_min_field(); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="presshub_ai_journalist_team_approval_wait_hours"><?php echo esc_html__( 'Approval wait', 'presshub-ai-editor' ); ?></label></th>
                        <td><?php $this->render_journalist_team_approval_wait_hours_field(); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="presshub_ai_approval_mailbox_enabled"><?php echo esc_html__( 'Read approval replies from the approval mailbox', 'presshub-ai-editor' ); ?></label></th>
                        <td><?php $this->render_approval_mailbox_enabled_field(); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="presshub_ai_approval_mailbox_folder"><?php echo esc_html__( 'Approval mailbox folder', 'presshub-ai-editor' ); ?></label></th>
                        <td><?php $this->render_approval_mailbox_folder_field(); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="presshub_ai_approval_mailbox_processed_folder"><?php echo esc_html__( 'Move handled approval replies to', 'presshub-ai-editor' ); ?></label></th>
                        <td><?php $this->render_approval_mailbox_processed_folder_field(); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="presshub_ai_approval_mailbox_max_messages"><?php echo esc_html__( 'Approval replies per check', 'presshub-ai-editor' ); ?></label></th>
                        <td><?php $this->render_approval_mailbox_max_messages_field(); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="presshub_ai_approval_mailbox_poll_minutes"><?php echo esc_html__( 'Approval email check interval', 'presshub-ai-editor' ); ?></label></th>
                        <td><?php $this->render_approval_mailbox_poll_minutes_field(); ?></td>
                    </tr>
                    <?php foreach ( $prompts as $role => $label ) : ?>
                        <?php
                        $option  = 'presshub_ai_journalist_team_prompt_' . $role;
                        $value   = (string) get_option( $option, '' );
                        $default = '';
                        try {
                            $default = PressHub_AI_Prompt_Loader::get_journalist_prompt( $role );
                        } catch ( \Throwable $e ) {
                            $default = '';
                        }
                        ?>
                        <tr>
                            <th scope="row"><label for="<?php echo esc_attr( $option ); ?>"><?php echo esc_html( $label ); ?></label></th>
                            <td>
                                <textarea name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" rows="7" class="large-text code" placeholder="<?php echo esc_attr__( 'Leave empty to use the built-in default instructions for this role...', 'presshub-ai-editor' ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
                                <p>
                                    <button type="button" class="button button-secondary presshub-show-default-prompt" data-target="<?php echo esc_attr( $option ); ?>" data-default="<?php echo esc_attr( $default ); ?>"><?php echo esc_html__( 'Load default template', 'presshub-ai-editor' ); ?></button>
                                    <button type="button" class="button button-secondary presshub-reset-prompt" data-target="<?php echo esc_attr( $option ); ?>" data-default=""><?php echo esc_html__( 'Clear', 'presshub-ai-editor' ); ?></button>
                                </p>
                                <p class="description"><?php echo esc_html__( 'Editable system prompt for this AI journalist role, with numbered history, comparison and restore. Empty uses the built-in default from the prompt asset.', 'presshub-ai-editor' ); ?></p>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p class="description"><?php echo esc_html__( 'The eight role models are in Settings → AI models (each follows the Research writer row unless changed). The Corrections budget is in Editorial knowledge → Advanced. Preview runs from the Daily Briefing Hub.', 'presshub-ai-editor' ); ?></p>

        <?php
    }

    /** #442: Maximum questions to human editors per article (0-3, default 1). */
    public function render_journalist_team_max_human_questions_field() {
        $option = 'presshub_ai_journalist_team_max_human_questions';
        ?>
        <input type="number" min="0" max="3" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::get_journalist_max_human_questions() ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Guidance, not a hard limit: prefer up to this many questions to human editors per article (0 to 3). One question may wait at a time as workflow safety. Default: 1.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #442: Wait for a human answer per question in minutes (5-120, default 30). */
    public function render_journalist_team_human_answer_wait_min_field() {
        $option = 'presshub_ai_journalist_team_human_answer_wait_min';
        ?>
        <input type="number" min="5" max="120" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::get_journalist_human_answer_wait_min() ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'How long one question to human editors waits before it expires (5 to 120 minutes). Waiting does not count against active work time. Default: 30.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #475 S2c: maximum searches per approval round (0-6, default 2). */
    public function render_research_round_max_searches_field() {
        $option = 'presshub_ai_research_round_max_searches';
        ?>
        <input type="number" min="0" max="6" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::get_research_round_max_searches() ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Guidance, not a hard limit: about how many searches the Research Orchestrator should dispatch during one approval-comment round (0 to 6). Cost and turn caps still apply. Default: 2.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #475 S2c: maximum revision loops per approval round (1-5, default 2). */
    public function render_research_round_max_loops_field() {
        $option = 'presshub_ai_research_round_max_loops';
        ?>
        <input type="number" min="1" max="5" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::get_research_round_max_loops() ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Revision loops the Research Orchestrator may run during one approval-comment round (1 to 5). Default: 2.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #475 S2c: Research approvers (multi-user checklist of eligible editors). */
    public function render_research_approvers_field() {
        $option   = 'presshub_ai_research_approvers';
        $selected = PressHub_AI_Settings_Storage::get_research_approvers();
        $editors  = class_exists( 'PressHub_AI_Journalist_Approval' ) ? PressHub_AI_Journalist_Approval::eligible_editors() : [];
        ?>
        <fieldset id="<?php echo esc_attr( $option ); ?>">
            <input type="hidden" name="<?php echo esc_attr( $option ); ?>_present" value="1" />
            <input type="hidden" name="<?php echo esc_attr( $option ); ?>[]" value="" />
            <?php if ( empty( $editors ) ) : ?>
                <p class="description"><?php echo esc_html__( 'No WordPress users with Daily Briefing permission and an email address were found.', 'presshub-ai-editor' ); ?></p>
            <?php else : ?>
                <?php foreach ( $editors as $editor ) : $eid = (int) $editor->ID; ?>
                    <label class="presshub-checkbox-row">
                        <input type="checkbox" name="<?php echo esc_attr( $option ); ?>[]" value="<?php echo esc_attr( (string) $eid ); ?>" <?php checked( in_array( $eid, $selected, true ) ); ?> />
                        <?php echo esc_html( (string) ( $editor->display_name ?: $editor->user_email ) . ' (' . $editor->user_email . ')' ); ?>
                    </label><br />
                <?php endforeach; ?>
            <?php endif; ?>
        </fieldset>
        <p class="description"><?php echo esc_html__( 'WordPress users with the Daily Briefing permission who receive every finished research article package. All active approvers must approve the same version; none is refused loudly with no fallback.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #445/#447: spacing between published research articles (0-360 minutes, default 90). */
    public function render_research_articles_stagger_min_field() {
        $option = 'presshub_ai_research_articles_stagger_min';
        ?>
        <input type="number" min="0" max="360" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::get_research_articles_stagger_min() ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Minimum spacing between published research articles for automatic Publish targets and Approval Editor approvals (0 to 360 minutes). 0 publishes immediately; above 0 each article reserves the next free future slot and never backdates. Default: 90.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #447: fallback grace after the morning brief before running without the podcast (0-240 min, default 45). */
    public function render_research_trigger_fallback_min_field() {
        $option = 'presshub_ai_research_trigger_fallback_min';
        ?>
        <input type="number" min="0" max="240" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::get_research_trigger_fallback_min() ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Minutes after the morning text briefing before the daily research run starts without the morning podcast (0 to 240). 0 always waits for the podcast. Default: 45.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #447: category assigned to research articles (0 = site default). */
    public function render_research_articles_category_field() {
        $option   = 'presshub_ai_research_articles_category';
        $selected = PressHub_AI_Settings_Storage::get_research_articles_category();
        if ( function_exists( 'wp_dropdown_categories' ) ) {
            wp_dropdown_categories( [
                'taxonomy'          => 'category',
                'hide_empty'        => false,
                'name'              => $option,
                'id'                => $option,
                'selected'          => $selected,
                'hierarchical'      => true,
                'show_option_none'  => __( 'Default Category', 'presshub-ai-editor' ),
                'option_none_value' => '0',
                'class'             => 'presshub-category-dropdown',
            ] );
        } else {
            echo '<select name="' . esc_attr( $option ) . '" id="' . esc_attr( $option ) . '" class="presshub-category-dropdown">';
            echo '<option value="0">' . esc_html__( 'Default Category', 'presshub-ai-editor' ) . '</option>';
            if ( function_exists( 'get_terms' ) ) {
                foreach ( (array) get_terms( [ 'taxonomy' => 'category', 'hide_empty' => false ] ) as $term ) {
                    $term_id   = (int) ( is_object( $term ) ? ( $term->term_id ?? 0 ) : ( $term['term_id'] ?? 0 ) );
                    $term_name = (string) ( is_object( $term ) ? ( $term->name ?? '' ) : ( $term['name'] ?? '' ) );
                    if ( $term_id <= 0 ) {
                        continue;
                    }
                    echo '<option value="' . esc_attr( (string) $term_id ) . '" ' . selected( $selected, $term_id, false ) . '>' . esc_html( $term_name ) . '</option>';
                }
            }
            echo '</select>';
        }
        echo '<p class="description">' . esc_html__( 'WordPress category assigned to research articles (0 uses the site default category). Choose an existing category. Default: 0.', 'presshub-ai-editor' ) . '</p>';
    }

    /** #445: approval wait in hours (1-168, default 24). */
    public function render_journalist_team_approval_wait_hours_field() {
        $option = 'presshub_ai_journalist_team_approval_wait_hours';
        ?>
        <input type="number" min="1" max="168" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::get_journalist_approval_wait_hours() ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'How long the Research approvers have to answer before the approval email is marked timed out (1 to 168 hours). Links expire; nothing publishes automatically. Default: 24.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #451: switch that turns approval-reply mailbox reading on (off by default). */
    public function render_approval_mailbox_enabled_field() {
        $option = 'presshub_ai_approval_mailbox_enabled';
        $url    = PressHub_Settings_Sections::url( 'connections', 'approval-mailbox' );
        ?>
        <label><input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="1" <?php checked( PressHub_AI_Settings_Storage::get_approval_mailbox_enabled() ); ?> /> <?php echo esc_html__( 'Read approval replies from the dedicated approval mailbox on the research tick', 'presshub-ai-editor' ); ?></label>
        <p class="description"><?php echo esc_html__( 'Off by default. When off, no reply is read and secure links behave exactly as before. The separate mailbox login is in Connections → Approval mailbox (never the Press inbox or the alert-email setting).', 'presshub-ai-editor' ); ?> <a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html__( 'Approval mailbox login', 'presshub-ai-editor' ); ?></a></p>
        <?php
    }

    public function render_approval_mailbox_folder_field() {
        $option = 'presshub_ai_approval_mailbox_folder';
        ?>
        <input type="text" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( PressHub_AI_Settings_Storage::get_approval_mailbox_folder() ); ?>" class="regular-text code" />
        <p class="description"><?php echo esc_html__( 'IMAP folder of the dedicated approval mailbox that holds approval replies (default INBOX).', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_approval_mailbox_processed_folder_field() {
        $option = 'presshub_ai_approval_mailbox_processed_folder';
        ?>
        <input type="text" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( PressHub_AI_Settings_Storage::get_approval_mailbox_processed_folder() ); ?>" class="regular-text code" />
        <p class="description"><?php echo esc_html__( 'Handled approval replies (accepted or rejected) are moved here so they are not read twice. Created if missing. Default: Processed.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_approval_mailbox_max_messages_field() {
        $option = 'presshub_ai_approval_mailbox_max_messages';
        ?>
        <input type="number" min="1" max="100" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::get_approval_mailbox_max_messages() ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Most approval replies read per check (1 to 100). Default: 20.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_approval_mailbox_poll_minutes_field() {
        $option = 'presshub_ai_approval_mailbox_poll_minutes';
        ?>
        <input type="number" min="1" max="60" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::get_approval_mailbox_poll_minutes() ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'How often to check the approval mailbox for replies (1 to 60 minutes). Default: 5 minutes.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #451: the dedicated approval mailbox login in Connections. */
    public function render_approval_mailbox_login_rows() {
        $host       = PressHub_AI_Settings_Storage::get_approval_mailbox_host();
        $port       = PressHub_AI_Settings_Storage::get_approval_mailbox_port();
        $encryption = PressHub_AI_Settings_Storage::get_approval_mailbox_encryption();
        $verify     = PressHub_AI_Settings_Storage::get_approval_mailbox_verify_ssl();
        $username   = PressHub_AI_Settings_Storage::get_approval_mailbox_username();
        $has_pass   = '' !== PressHub_AI_Settings_Storage::get_approval_mailbox_password();
        $timeout    = PressHub_AI_Settings_Storage::get_approval_mailbox_timeout();
        $smtp_host  = PressHub_AI_Settings_Storage::get_approval_mailbox_smtp_host();
        $smtp_port  = PressHub_AI_Settings_Storage::get_approval_mailbox_smtp_port();
        $smtp_enc   = PressHub_AI_Settings_Storage::get_approval_mailbox_smtp_encryption();
        $sent_folder = PressHub_AI_Settings_Storage::get_approval_mailbox_sent_folder();
        ?>
        <tr>
            <th scope="row"><label for="presshub_ai_approval_mailbox_host"><?php echo esc_html__( 'Incoming Mail Server (IMAP)', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <input type="text" name="presshub_ai_approval_mailbox_host" id="presshub_ai_approval_mailbox_host" value="<?php echo esc_attr( $host ); ?>" class="regular-text code" placeholder="imap.example.com" />
                <label for="presshub_ai_approval_mailbox_port" class="ph-margin-left-8px"><?php echo esc_html__( 'Port', 'presshub-ai-editor' ); ?></label>
                <input type="number" min="1" max="65535" name="presshub_ai_approval_mailbox_port" id="presshub_ai_approval_mailbox_port" value="<?php echo esc_attr( (string) $port ); ?>" class="small-text" />
                <select name="presshub_ai_approval_mailbox_encryption" id="presshub_ai_approval_mailbox_encryption">
                    <option value="ssl" <?php selected( $encryption, 'ssl' ); ?>><?php echo esc_html__( 'SSL/TLS (port 993)', 'presshub-ai-editor' ); ?></option>
                    <option value="tls" <?php selected( $encryption, 'tls' ); ?>><?php echo esc_html__( 'STARTTLS (port 143)', 'presshub-ai-editor' ); ?></option>
                    <option value="none" <?php selected( $encryption, 'none' ); ?>><?php echo esc_html__( 'None (not recommended)', 'presshub-ai-editor' ); ?></option>
                </select>
                <p><label><input type="checkbox" name="presshub_ai_approval_mailbox_verify_ssl" id="presshub_ai_approval_mailbox_verify_ssl" value="1" <?php checked( $verify ); ?> /> <?php echo esc_html__( 'Verify the server certificate (turn off only if the mail server uses a self-signed certificate)', 'presshub-ai-editor' ); ?></label></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_approval_mailbox_username"><?php echo esc_html__( 'Mailbox Username', 'presshub-ai-editor' ); ?></label></th>
            <td><input type="text" name="presshub_ai_approval_mailbox_username" id="presshub_ai_approval_mailbox_username" value="<?php echo esc_attr( $username ); ?>" class="regular-text" autocomplete="off" placeholder="approvals@example.com" />
                <p class="description"><?php echo esc_html__( 'Usually the mailbox email address; when it is an email address it is also used as the Reply-To address of approval emails.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_approval_mailbox_password"><?php echo esc_html__( 'Mailbox Password', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <?php
                PressHub_Secret_Field::render( [
                    'name'          => 'presshub_ai_approval_mailbox_password',
                    'masked'        => $has_pass ? '••••••••' : '',
                    'remove_name'   => 'presshub_ai_remove_approval_mailbox_password',
                    'remove_label'  => __( 'Remove the saved password', 'presshub-ai-editor' ),
                    'placeholder'   => __( 'Type the new password', 'presshub-ai-editor' ),
                    'replace_label' => __( 'Replace password', 'presshub-ai-editor' ),
                    'add_label'     => __( 'Add password', 'presshub-ai-editor' ),
                ] );
                ?>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_approval_mailbox_smtp_host"><?php echo esc_html__( 'Outgoing Mail Server (SMTP)', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <input type="text" name="presshub_ai_approval_mailbox_smtp_host" id="presshub_ai_approval_mailbox_smtp_host" value="<?php echo esc_attr( $smtp_host ); ?>" class="regular-text code" placeholder="smtp.example.com" />
                <label for="presshub_ai_approval_mailbox_smtp_port" class="ph-margin-left-8px"><?php echo esc_html__( 'Port', 'presshub-ai-editor' ); ?></label>
                <input type="number" min="1" max="65535" name="presshub_ai_approval_mailbox_smtp_port" id="presshub_ai_approval_mailbox_smtp_port" value="<?php echo esc_attr( (string) $smtp_port ); ?>" class="small-text" />
                <select name="presshub_ai_approval_mailbox_smtp_encryption" id="presshub_ai_approval_mailbox_smtp_encryption">
                    <option value="tls" <?php selected( $smtp_enc, 'tls' ); ?>><?php echo esc_html__( 'STARTTLS (port 587)', 'presshub-ai-editor' ); ?></option>
                    <option value="ssl" <?php selected( $smtp_enc, 'ssl' ); ?>><?php echo esc_html__( 'SSL/TLS (port 465)', 'presshub-ai-editor' ); ?></option>
                    <option value="none" <?php selected( $smtp_enc, 'none' ); ?>><?php echo esc_html__( 'None (not recommended)', 'presshub-ai-editor' ); ?></option>
                </select>
                <p class="description"><?php echo esc_html__( 'Approval emails, resends and report emails are sent through this server signed in as the mailbox username and password below, with From set to the mailbox address.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_approval_mailbox_sent_folder"><?php echo esc_html__( 'Sent folder', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <input type="text" name="presshub_ai_approval_mailbox_sent_folder" id="presshub_ai_approval_mailbox_sent_folder" value="<?php echo esc_attr( $sent_folder ); ?>" class="regular-text code" />
                <p class="description"><?php echo esc_html__( 'Folder where sent approval emails are saved on the mailbox for backup; PressHub also keeps its own record.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_approval_mailbox_timeout"><?php echo esc_html__( 'Connection timeout', 'presshub-ai-editor' ); ?></label></th>
            <td><input type="number" min="5" max="120" name="presshub_ai_approval_mailbox_timeout" id="presshub_ai_approval_mailbox_timeout" value="<?php echo esc_attr( (string) $timeout ); ?>" class="small-text" /> <?php echo esc_html__( 'seconds', 'presshub-ai-editor' ); ?></td>
        </tr>
        <tr>
            <th scope="row"><?php echo esc_html__( 'Status', 'presshub-ai-editor' ); ?></th>
            <td>
                <?php echo PressHub_Connection_Status::render_pill( 'approval_mailbox' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                <button type="button" class="button" id="presshub-ai-test-approval-mailbox"><?php echo esc_html__( 'Test connection', 'presshub-ai-editor' ); ?></button>
                <span class="ph-float-none spinner" id="presshub-ai-test-approval-mailbox-spinner"></span>
                <span id="presshub-ai-test-approval-mailbox-result" role="status" aria-live="polite"></span>
                <p class="description"><?php echo esc_html__( 'Uses the saved settings for incoming (IMAP) and outgoing (SMTP): save first if you changed anything. Nothing is moved or marked during the test.', 'presshub-ai-editor' ); ?></p>
                <p><a href="<?php echo esc_url( PressHub_Settings_Sections::url( 'daily-briefing', 'presshub_ai_approval_mailbox_enabled' ) ); ?>"><?php echo esc_html__( 'Reading switch, folder and limit are in Daily Briefing → Research articles', 'presshub-ai-editor' ); ?></a></p>
            </td>
        </tr>
        <?php
    }

    /** #474 S2b: Academic search connection login in Connections. */
    public function render_academic_search_login_rows() {
        ?>
        <tr>
            <th scope="row"><label for="presshub_ai_research_academic_contact_email"><?php echo esc_html__( 'Contact email', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <?php $this->render_research_academic_contact_email_field(); ?>
                <p class="description"><?php echo esc_html__( 'OpenAlex and Crossref use this email in their polite-pool requests (mailto). Required while academic search is on.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_research_academic_openalex_api_key"><?php echo esc_html__( 'OpenAlex API key', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <?php $this->render_research_academic_openalex_api_key_field(); ?>
                <p class="description"><?php echo esc_html__( 'Used for OpenAlex requests. Crossref needs no key and uses the contact email above. The saved key is never shown.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><?php echo esc_html__( 'Status', 'presshub-ai-editor' ); ?></th>
            <td>
                <?php echo PressHub_Connection_Status::render_pill( 'academic_search' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                <button type="button" class="button" id="presshub-ai-test-academic-search"><?php echo esc_html__( 'Test connection', 'presshub-ai-editor' ); ?></button>
                <span class="ph-float-none spinner" id="presshub-ai-test-academic-search-spinner"></span>
                <span id="presshub-ai-test-academic-search-result" role="status" aria-live="polite"></span>
                <p class="description"><?php echo esc_html__( 'Uses the saved settings: save first if you changed anything. It queries OpenAlex and Crossref once each.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <?php
    }

    public function render_section_editorial_knowledge() {
        $groups = PressHub_Settings_Sections::visible_groups( 'editorial-knowledge' );
        $this->group_start( 'knowledge-fiches', $groups['knowledge-fiches'] );
        $this->render_knowledge_tab();
        $this->group_end();

        $this->group_start( 'knowledge-memory', $groups['knowledge-memory'], __( 'A tiered memory of past coverage keeps story continuity across briefings and podcast episodes.', 'presshub-ai-editor' ) );
        $this->render_editorial_memory_section();
        $this->group_end();
    }

    public function render_section_social_publishing() {
        $social = $this->social_render();
        if ( ! $social ) {
            echo '<p>' . esc_html__( 'The PressHub Social module is not loaded.', 'presshub-ai-editor' ) . '</p>';
            return;
        }
        $groups = PressHub_Settings_Sections::visible_groups( 'social-publishing' );

        $this->group_start( 'platforms', $groups['platforms'] );
        $social->render_settings_sections( 'presshub_social_general' );
        $this->group_end();

        $this->group_start( 'post-copy', $groups['post-copy'] );
        $social->render_settings_sections( 'presshub_social_ai', [ 'presshub_social_ai_sec' ] );
        echo '<details class="presshub-settings-advanced" id="post-copy-advanced"><summary>' . esc_html__( 'Advanced: prompts and templates', 'presshub-ai-editor' ) . '</summary>';
        $social->render_settings_sections( 'presshub_social_prompts' );
        $social->render_prompts_reset_box();
        echo '</details>';
        $this->group_end();

        $this->group_start( 'images-video', $groups['images-video'] );
        $social->render_settings_sections( 'presshub_social_ai', [], [ 'presshub_social_ai_sec' ] );
        $this->group_end();

        $this->group_start( 'shorts', $groups['shorts'] );
        $social->render_shorts_readiness_notice();
        $social->render_settings_sections( 'presshub_social_shorts' );
        echo '<details class="presshub-settings-advanced presshub-shorts-prompts" id="presshub-shorts-prompts"><summary>' . esc_html__( 'Advanced: Shorts prompts (script, image, narration, music)', 'presshub-ai-editor' ) . '</summary>';
        $social->render_settings_sections( 'presshub_social_shorts_prompts' );
        echo '</details>';
        $this->group_end();

        $this->group_start( 'social-strips', $groups['social-strips'] );
        $social->render_settings_sections( 'presshub_social_strips' );
        $this->group_end();

        $this->group_start( 'queue', $groups['queue'] );
        $social->render_settings_sections( 'presshub_social_queue' );
        $this->group_end();
    }

    public function render_section_social_listening() {
        $groups = PressHub_Settings_Sections::visible_groups( 'social-listening' );
        ?>
        <section id="social-listening-monitoring" class="presshub-settings-group" aria-labelledby="social-listening-monitoring-title">

                    <?php $this->render_monitored_accounts_list(); ?>
                    <table class="form-table" role="presentation">
                        <tbody>
                            <?php $this->render_social_monitor_rows(); ?>
                        </tbody>
                    </table>
        </section>
        <section id="social-listening-trending" class="presshub-settings-group" aria-label="<?php echo esc_attr__( 'Trending in Cyprus', 'presshub-ai-editor' ); ?>">

                    <table class="form-table" role="presentation">
                        <tbody>
                            <?php $this->render_social_trending_rows(); ?>
                        </tbody>
                    </table>
        </section>
        <?php
    }

    public function render_section_site_system() {
        $groups = PressHub_Settings_Sections::visible_groups( 'site-system' );
        $this->group_start( 'link-previews', $groups['link-previews'] );
        $this->render_section_with_fields( 'presshub_ai_social', '' );
        $this->group_end();

        $this->group_start( 'logging-retention', $groups['logging-retention'] );
        $this->render_logging_section();
        $this->render_retention_table();
        $this->render_log_export_limits_table();
        ?>
        <table class="form-table" role="presentation">
            <tbody>
                <tr>
                    <th scope="row"><label for="presshub_ai_backup_keep"><?php echo esc_html__( 'Backups to keep', 'presshub-ai-editor' ); ?></label></th>
                    <td><?php $this->render_backup_keep_field(); ?></td>
                </tr>
                <tr>
                    <th scope="row"><label for="presshub_ai_log_level"><?php echo esc_html__( 'Diagnostic Log Level', 'presshub-ai-editor' ); ?></label></th>
                    <td><?php $this->render_log_level_field(); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php echo esc_html__( 'Raw debug dump: prompts', 'presshub-ai-editor' ); ?></th>
                    <td><?php $this->render_debug_prompts_field(); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php echo esc_html__( 'Raw debug dump: TTS payloads', 'presshub-ai-editor' ); ?></th>
                    <td><?php $this->render_log_tts_payloads_field(); ?></td>
                </tr>
            </tbody>
        </table>
        <?php
        $this->group_end();

        $this->group_start( 'rate-limits', $groups['rate-limits'] );
        $this->render_rate_limits_section();
        ?>
        <table class="form-table" role="presentation">
            <tbody>
                <tr>
                    <th scope="row"><?php echo esc_html__( 'Enable Per-User Rate Limit', 'presshub-ai-editor' ); ?></th>
                    <td><?php $this->render_rate_limit_enabled_field(); ?></td>
                </tr>
                <tr>
                    <th scope="row"><label for="presshub_ai_rate_limit_per_hour"><?php echo esc_html__( 'Requests per Window', 'presshub-ai-editor' ); ?></label></th>
                    <td><?php $this->render_rate_limit_per_hour_field(); ?></td>
                </tr>
                <tr>
                    <th scope="row"><label for="presshub_ai_rate_limit_window_seconds"><?php echo esc_html__( 'Window Length (seconds)', 'presshub-ai-editor' ); ?></label></th>
                    <td><?php $this->render_rate_limit_window_seconds_field(); ?></td>
                </tr>
            </tbody>
        </table>
        <?php
        $this->group_end();

        $this->group_start( 'diagnostics', $groups['diagnostics'] );
        $this->render_diagnostics_section();
        ?>
        <h4><?php echo esc_html__( 'Diagnostic Inspector', 'presshub-ai-editor' ); ?></h4>
        <p><?php echo esc_html__( 'Inspect internal application logs, raw LLM prompt/response JSON lines, and TTS audio synthesis payloads with trace correlation.', 'presshub-ai-editor' ); ?></p>
                    
                    <div class="ph-display-flex ph-gap-8px ph-align-items-center ph-margin-bottom-10px ph-flex-wrap-wrap ph-background-f6f7f7 ph-padding-10px ph-border-radius-4px ph-border-1px-solid-dcdcde presshub-inspector-toolbar">
                        <div>
                            <label for="presshub-ai-log-target" class="ph-font-weight-600 ph-margin-right-4px"><?php esc_html_e( 'Target:', 'presshub-ai-editor' ); ?></label>
                            <select id="presshub-ai-log-target" class="presshub-no-dirty">
                                <option value="app"><?php esc_html_e( 'Application Log (app)', 'presshub-ai-editor' ); ?></option>
                                <option value="prompts"><?php esc_html_e( 'LLM Prompts & Responses (prompts)', 'presshub-ai-editor' ); ?></option>
                                <option value="tts"><?php esc_html_e( 'TTS Audio Payloads (tts)', 'presshub-ai-editor' ); ?></option>
                            </select>
                        </div>

                        <div class="ph-flex-grow-1 ph-min-width-200px">
                            <input type="text" id="presshub-ai-log-search" class="ph-width-100pct presshub-no-dirty regular-text" placeholder="<?php esc_attr_e( 'Filter by search term or Trace ID (e.g. tr_...)...', 'presshub-ai-editor' ); ?>" />
                        </div>

                        <div>
                            <select id="presshub-ai-log-lines" class="ph-width-90px presshub-no-dirty">
                                <option value="25"><?php esc_html_e( '25 lines', 'presshub-ai-editor' ); ?></option>
                                <option value="50" selected="selected"><?php esc_html_e( '50 lines', 'presshub-ai-editor' ); ?></option>
                                <option value="100"><?php esc_html_e( '100 lines', 'presshub-ai-editor' ); ?></option>
                                <option value="200"><?php esc_html_e( '200 lines', 'presshub-ai-editor' ); ?></option>
                            </select>
                        </div>

                        <div class="ph-display-flex ph-gap-6px ph-align-items-center">
                            <button type="button" id="presshub-ai-refresh-logs" class="button button-secondary">
                                <span class="ph-vertical-align-text-top ph-font-size-16px ph-width-16px ph-height-16px dashicons dashicons-update"></span>
                                <?php esc_html_e( 'Refresh', 'presshub-ai-editor' ); ?>
                            </button>
                            <button type="button" id="presshub-ai-download-log" class="button button-secondary">
                                <span class="ph-vertical-align-text-top ph-font-size-16px ph-width-16px ph-height-16px dashicons dashicons-download"></span>
                                <?php esc_html_e( 'Download', 'presshub-ai-editor' ); ?>
                            </button>
                            <select id="presshub-ai-download-target" class="ph-font-size-12px ph-height-30px presshub-no-dirty">
                                <option value="active"><?php esc_html_e( 'Active Target', 'presshub-ai-editor' ); ?></option>
                                <option value="app"><?php esc_html_e( 'Application Log (.log)', 'presshub-ai-editor' ); ?></option>
                                <option value="prompts"><?php esc_html_e( 'Prompts & Responses (.jsonl)', 'presshub-ai-editor' ); ?></option>
                                <option value="tts"><?php esc_html_e( 'TTS Payloads (.jsonl)', 'presshub-ai-editor' ); ?></option>
                                <option value="all"><?php esc_html_e( 'All 3 Logs (ZIP)', 'presshub-ai-editor' ); ?></option>
                            </select>
                            <button type="button" id="presshub-ai-clear-logs" class="ph-color-b32d2e button button-secondary">
                                <?php esc_html_e( 'Clear Log', 'presshub-ai-editor' ); ?>
                            </button>
                            <select id="presshub-ai-clear-target" class="ph-font-size-12px ph-height-30px presshub-no-dirty">
                                <option value="active"><?php esc_html_e( 'Active Target', 'presshub-ai-editor' ); ?></option>
                                <option value="all"><?php esc_html_e( 'All 3 Logs', 'presshub-ai-editor' ); ?></option>
                            </select>
                            <span id="presshub-ai-log-spinner" class="spinner" role="status"><span class="screen-reader-text"></span></span>
                        </div>
                    </div>

                    <div id="presshub-ai-log-meta-bar" class="ph-margin-bottom-8px ph-font-size-12px ph-color-50575e ph-display-flex ph-justify-content-space-between ph-align-items-center">
                        <span id="presshub-ai-log-status"><?php esc_html_e( 'Click "Refresh" to load diagnostic entries...', 'presshub-ai-editor' ); ?></span>
                        <span id="presshub-ai-log-file-info" class="ph-font-family-monospace"></span>
                    </div>

                    <textarea id="presshub-ai-log-viewer" rows="14" class="ph-font-size-12px ph-background-1e1e1e ph-color-d4d4d4 ph-font-family-monospace large-text code presshub-no-dirty" readonly="readonly" placeholder="<?php echo esc_attr__( 'Click "Refresh" to load diagnostic entries...', 'presshub-ai-editor' ); ?>"></textarea>
                    
                    <div id="presshub-ai-log-cards" class="ph-display-none ph-max-height-520px ph-overflow-y-auto ph-border-1px-solid-c3c4c7 ph-background-f0f0f1 ph-padding-10px ph-border-radius-4px presshub-log-cards-container presshub-no-dirty"></div>
        <?php
        $this->group_end();
    }

    /**
     * Site & system → Logging & retention: every retention period in one
     * table (#246), including editorial memory.
     */
    public function render_retention_table() {
        $rows = [
            'presshub_ai_research_retention_days'          => [ __( 'Research log', 'presshub-ai-editor' ), 'render_research_retention_days_field' ],
            'presshub_ai_generation_record_retention_days' => [ __( 'Generation records', 'presshub-ai-editor' ), 'render_generation_record_retention_days_field' ],
            'presshub_ai_log_file_retention_days'          => [ __( 'Log files', 'presshub-ai-editor' ), 'render_log_file_retention_days_field' ],
            'presshub_ai_token_log_retention_days'         => [ __( 'Token log', 'presshub-ai-editor' ), 'render_token_log_retention_days_field' ],
            'presshub_ai_audit_log_retention_days'         => [ __( 'Audit log', 'presshub-ai-editor' ), 'render_audit_log_retention_days_field' ],
            'presshub_ai_memory_retention_days'            => [ __( 'Editorial memory', 'presshub-ai-editor' ), 'render_memory_retention_days_field' ],
            'presshub_ai_research_orchestrator_result_retention_days' => [ __( 'Orchestrator tool results', 'presshub-ai-editor' ), 'render_research_orchestrator_result_retention_days_field' ],
        ];
        ?>
        <table class="form-table presshub-retention-table" role="presentation" id="presshub-retention-table">
            <caption class="presshub-retention-caption"><?php echo esc_html__( 'How long PressHub keeps each kind of record (days)', 'presshub-ai-editor' ); ?></caption>
            <tbody>
                <?php foreach ( $rows as $option => $row ) : ?>
                    <tr>
                        <th scope="row"><label for="<?php echo esc_attr( $option ); ?>"><?php echo esc_html( $row[0] ); ?></label></th>
                        <td><?php $this->{$row[1]}(); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    /**
     * Site & system -> Logging & retention: limits for Export logs & diagnostics (#456).
     */
    public function render_log_export_limits_table(): void {
        $rows = [
            'presshub_ai_log_export_max_span_days' => [ __( 'Log export max time span (days)', 'presshub-ai-editor' ), 'render_log_export_max_span_days_field' ],
            'presshub_ai_log_export_max_size_mb'   => [ __( 'Log export max download size (MB)', 'presshub-ai-editor' ), 'render_log_export_max_size_mb_field' ],
            'presshub_ai_log_export_collapse_repeats' => [ __( 'Collapse identical repeated export rows', 'presshub-ai-editor' ), 'render_log_export_collapse_repeats_field' ],
            'presshub_ai_export_pull_rate_limit_per_hour' => [ __( 'Export pull rate limit', 'presshub-ai-editor' ), 'render_export_pull_rate_limit_field' ],
        ];
        ?>
        <table class="form-table presshub-retention-table" role="presentation" id="presshub-log-export-limits">
            <caption class="presshub-retention-caption"><?php echo esc_html__( 'Export logs & diagnostics limits', 'presshub-ai-editor' ); ?></caption>
            <tbody>
                <?php foreach ( $rows as $option => $row ) : ?>
                    <tr>
                        <th scope="row"><label for="<?php echo esc_attr( $option ); ?>"><?php echo esc_html( $row[0] ); ?></label></th>
                        <td><?php $this->{$row[1]}(); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    public function render_log_export_max_span_days_field(): void {
        $option = 'presshub_ai_log_export_max_span_days';
        $value  = PressHub_AI_Settings_Storage::get_log_export_max_span_days();
        ?>
        <input type="number" min="1" max="366" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
        <span class="description"><?php echo esc_html__( 'days', 'presshub-ai-editor' ); ?></span>
        <?php self::registry_help( $option ); ?>
        <?php
    }

    public function render_log_export_max_size_mb_field(): void {
        $option = 'presshub_ai_log_export_max_size_mb';
        $value  = PressHub_AI_Settings_Storage::get_log_export_max_size_mb();
        ?>
        <input type="number" min="1" max="200" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
        <span class="description"><?php echo esc_html__( 'MB', 'presshub-ai-editor' ); ?></span>
        <?php self::registry_help( $option ); ?>
        <?php
    }

    public function render_log_export_collapse_repeats_field(): void {
        $option  = 'presshub_ai_log_export_collapse_repeats';
        $enabled = PressHub_AI_Settings_Storage::get_log_export_collapse_repeats();
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
        <label for="<?php echo esc_attr( $option ); ?>">
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="1" <?php checked( true, $enabled ); ?> />
            <?php echo esc_html__( 'Collapse identical repeated rows in app_log, debug.log and audit_log into one row with a repeat count and first/last times.', 'presshub-ai-editor' ); ?>
        </label>
        <?php self::registry_help( $option ); ?>
        <?php
    }

    public function render_export_pull_rate_limit_field(): void {
        $option = 'presshub_ai_export_pull_rate_limit_per_hour';
        $value  = PressHub_AI_Settings_Storage::get_export_pull_rate_limit_per_hour();
        ?>
        <input type="number" min="1" max="240" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
        <span class="description"><?php echo esc_html__( 'requests per hour', 'presshub-ai-editor' ); ?></span>
        <?php self::registry_help( $option ); ?>
        <?php
    }

    /**
     * Prints the settings registry's help text for $key as the field's
     * description line (#260). Prints nothing when the key has no help.
     */
    public static function registry_help( string $key ): void {
        $entry = class_exists( 'PressHub_Settings_Registry' ) ? PressHub_Settings_Registry::get( $key ) : null;
        $help  = is_array( $entry ) ? PressHub_Settings_Registry::translated( (string) ( $entry['help'] ?? '' ) ) : '';
        if ( '' === $help ) {
            return;
        }
        echo '<p class="description">' . esc_html( $help ) . '</p>';
    }

    /**
     * Helper to render active configured providers as select options.
     */
    public static function get_active_providers_options( string $current_val = '', string $default_label = '' ): string {
        $providers = class_exists( 'PressHub_AI_Provider_Store' ) ? PressHub_AI_Provider_Store::get_all( true ) : [];
        $html = '';
        if ( '' !== $default_label ) {
            $selected = ( '' === $current_val ) ? ' selected="selected"' : '';
            $html .= '<option value=""' . $selected . '>' . esc_html( $default_label ) . '</option>';
        }
        $has_options = false;
        foreach ( $providers as $prov ) {
            if ( empty( $prov['enabled'] ) || ( empty( $prov['api_key'] ) && 'ollama_local' !== ( $prov['type'] ?? '' ) ) ) {
                continue;
            }
            $has_options = true;
            $id    = $prov['id'] ?? ( $prov['type'] ?? '' );
            $name  = $prov['name'] ?? ucfirst( $id );
            $model = $prov['default_model'] ?? '';
            $label = $name . ( $model ? ' (' . $model . ')' : '' ) . ( empty( $prov['enabled'] ) ? ' [' . __( 'Disabled', 'presshub-ai-editor' ) . ']' : '' );
            $selected = ( $current_val === $id ) ? ' selected="selected"' : '';
            $html .= '<option value="' . esc_attr( $id ) . '"' . $selected . '>' . esc_html( $label ) . '</option>';
        }
        if ( ! $has_options && '' === $default_label ) {
            $html .= '<option value="" selected="selected">' . esc_html__( '-- No Active Providers Configured --', 'presshub-ai-editor' ) . '</option>';
        }
        return $html;
    }

    /**
     * Helper to render active configured speech providers (Gemini) as select options.
     */
    public static function get_speech_providers_options( string $selected_id = '', string $default_label = '' ): string {
        $providers = class_exists( 'PressHub_AI_Provider_Store' ) ? PressHub_AI_Provider_Store::get_all( true ) : [];
        $html = '';
        if ( '' !== $default_label ) {
            $selected = ( '' === $selected_id ) ? ' selected="selected"' : '';
            $html .= '<option value=""' . $selected . '>' . esc_html( $default_label ) . '</option>';
        }
        $has_options = false;
        foreach ( $providers as $prov ) {
            if ( ( $prov['type'] ?? '' ) !== 'gemini' || empty( $prov['enabled'] ) || empty( $prov['api_key'] ) ) {
                continue;
            }
            $has_options = true;
            $id    = $prov['id'] ?? ( $prov['type'] ?? '' );
            $name  = $prov['name'] ?? ucfirst( $id );
            $model = $prov['default_model'] ?? '';
            $label = $name . ( $model ? ' (' . $model . ')' : '' );
            $selected = ( $selected_id === $id ) ? ' selected="selected"' : '';
            $html .= '<option value="' . esc_attr( $id ) . '"' . $selected . '>' . esc_html( $label ) . '</option>';
        }
        if ( ! $has_options && '' === $default_label ) {
            $html .= '<option value="" selected="selected">' . esc_html__( '-- No Gemini Provider Configured --', 'presshub-ai-editor' ) . '</option>';
        }
        return $html;
    }

    /**
     * Render the grid of provider cards.
     */
    public function render_providers_grid(): void {
        require_once __DIR__ . '/class-provider-store.php';
        require_once __DIR__ . '/class-provider-defaults.php';
        $providers = PressHub_AI_Provider_Store::get_all( true );
        ?>
        <div class="ph-display-flex ph-justify-content-space-between ph-align-items-center ph-margin-bottom-20px presshub-providers-header">
            <div>
                <h2><?php echo esc_html__( 'Configured AI Providers', 'presshub-ai-editor' ); ?></h2>
                <p><?php echo esc_html__( 'Manage standard AI engines (OpenAI, Anthropic, Gemini, Groq, Mistral, DeepSeek, Local Ollama) and custom OpenAI-compatible endpoints.', 'presshub-ai-editor' ); ?></p>
            </div>
            <button type="button" class="ph-display-inline-flex ph-align-items-center ph-gap-6px button button-primary presshub-add-provider-btn" id="presshub-add-provider-btn">
                <span class="ph-font-size-16px ph-width-16px ph-height-16px dashicons dashicons-plus-alt2"></span>
                <?php echo esc_html__( 'Add Provider', 'presshub-ai-editor' ); ?>
            </button>
        </div>

        <div class="presshub-providers-grid" id="presshub-providers-grid">
            <?php if ( empty( $providers ) ) : ?>
                <div class="ph-grid-column-1-1 ph-padding-30px ph-text-align-center ph-background-fff ph-border-1px-dashed-ccd0d4 ph-border-radius-6px presshub-no-providers">
                    <p><?php echo esc_html__( 'No AI providers configured yet. Click "Add Provider" above to create one.', 'presshub-ai-editor' ); ?></p>
                </div>
            <?php else : ?>
                <?php foreach ( $providers as $provider ) :
                    $id          = $provider['id'] ?? '';
                    $name        = $provider['name'] ?? ucfirst( $id );
                    $type        = $provider['type'] ?? 'openai';
                    $model       = $provider['default_model'] ?? '';
                    $timeout     = $provider['timeout'] ?? 300;
                    $temp        = $provider['temperature'] ?? 0.7;
                    $max_tokens  = $provider['max_tokens'] ?? PressHub_AI_Provider_Defaults::default_max_tokens();
                    $enabled     = ! empty( $provider['enabled'] );
                    $is_system   = ! empty( $provider['is_system'] );
                    $has_key     = ! empty( $provider['api_key'] );
                ?>
                <div class="presshub-provider-card <?php echo $enabled ? 'is-enabled' : 'is-disabled'; ?>" data-provider-id="<?php echo esc_attr( $id ); ?>" data-provider-type="<?php echo esc_attr( $type ); ?>" data-provider-has-key="<?php echo $has_key ? '1' : '0'; ?>" data-provider-masked-key="<?php echo esc_attr( $has_key ? self::mask_key( $provider['api_key'] ) : '' ); ?>">
                    <div class="presshub-card-top">
                        <div class="presshub-card-title-wrap">
                            <span class="presshub-provider-badge presshub-badge-<?php echo esc_attr( function_exists( 'sanitize_html_class' ) ? sanitize_html_class( $type ) : self::sanitize_slug( $type ) ); ?>"><?php echo esc_html( strtoupper( $type ) ); ?></span>
                            <h3 class="presshub-card-name"><?php echo esc_html( $name ); ?></h3>
                        </div>
                        <div class="presshub-card-status">
                            <span class="presshub-status-pill <?php echo $enabled ? 'pill-active' : 'pill-inactive'; ?>">
                                <?php echo $enabled ? esc_html__( 'Active', 'presshub-ai-editor' ) : esc_html__( 'Disabled', 'presshub-ai-editor' ); ?>
                            </span>
                        </div>
                    </div>

                    <div class="presshub-card-body">
                        <div class="presshub-meta-row">
                            <span class="presshub-meta-label"><?php echo esc_html__( 'Default Model:', 'presshub-ai-editor' ); ?></span>
                            <span class="presshub-meta-val code"><strong><?php echo esc_html( $model ?: '-' ); ?></strong></span>
                        </div>
                        <div class="presshub-meta-row">
                            <span class="presshub-meta-label"><?php echo esc_html__( 'Tuning:', 'presshub-ai-editor' ); ?></span>
                            <span class="presshub-meta-val"><?php echo sprintf( 'Temp: %s | Max Output: %s | %ss', esc_html( (string) $temp ), esc_html( function_exists( 'number_format_i18n' ) ? number_format_i18n( $max_tokens ) : number_format( $max_tokens ) ), esc_html( (string) $timeout ) ); ?></span>
                        </div>
                        <div class="presshub-meta-row">
                            <span class="presshub-meta-label"><?php echo esc_html__( 'Credentials:', 'presshub-ai-editor' ); ?></span>
                            <span class="presshub-meta-val"><?php echo $has_key ? '<span class="code">' . esc_html( self::mask_key( $provider['api_key'] ) ) . '</span>' : ( 'ollama_local' === $type ? esc_html__( 'Not required', 'presshub-ai-editor' ) : '<span class="ph-color-d63638 presshub-missing-key">' . esc_html__( 'No API Key set', 'presshub-ai-editor' ) . '</span>' ); ?></span>
                        </div>
                    </div>

                    <div class="presshub-meta-row presshub-card-conn">
                        <span class="presshub-meta-label"><?php echo esc_html__( 'Status:', 'presshub-ai-editor' ); ?></span>
                        <span class="presshub-meta-val"><?php echo PressHub_Connection_Status::render_pill( 'provider:' . ( function_exists( 'sanitize_key' ) ? sanitize_key( (string) $id ) : (string) $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
                    </div>

                    <div class="presshub-card-footer">
                        <button type="button" class="button button-secondary presshub-test-provider-btn" data-provider-id="<?php echo esc_attr( $id ); ?>">
                            <span class="ph-vertical-align-middle ph-margin-top-2px dashicons dashicons-update"></span>
                            <?php echo esc_html__( 'Test Connection', 'presshub-ai-editor' ); ?>
                        </button>
                        <button type="button" class="button button-secondary presshub-edit-provider-btn" data-provider-id="<?php echo esc_attr( $id ); ?>">
                            <?php echo esc_html__( 'Edit', 'presshub-ai-editor' ); ?>
                        </button>
                        <?php if ( ! $is_system ) : ?>
                        <button type="button" class="button button-link-delete presshub-delete-provider-btn" data-provider-id="<?php echo esc_attr( $id ); ?>" data-provider-name="<?php echo esc_attr( $name ); ?>">
                            <?php echo esc_html__( 'Delete', 'presshub-ai-editor' ); ?>
                        </button>
                        <?php endif; ?>
                        <span class="spinner presshub-card-spinner" role="status"></span>
                    </div>
                    <div class="ph-display-none ph-margin-top-10px ph-font-size-12px presshub-card-test-result"></div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Render the Add/Edit Provider Modal Dialog.
     */
    public function render_provider_modal(): void {
        require_once __DIR__ . '/class-provider-defaults.php';
        $templates = PressHub_AI_Provider_Defaults::get_templates();
        ?>
        <div id="presshub-provider-modal" class="ph-display-none presshub-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="presshub-provider-modal-title">
            <div class="presshub-modal presshub-provider-modal-content">
                <div class="ph-display-flex ph-justify-content-space-between ph-align-items-center ph-padding-14px-20px ph-border-bottom-1px-solid-dcdcde presshub-modal-header">
                    <h2 id="presshub-provider-modal-title" class="ph-margin-0 ph-font-size-16px"><?php echo esc_html__( 'Add / Edit AI Provider', 'presshub-ai-editor' ); ?></h2>
                    <button type="button" class="ph-background-none ph-border-none ph-font-size-20px ph-cursor-pointer ph-color-666 presshub-modal-close" aria-label="<?php echo esc_attr__( 'Close', 'presshub-ai-editor' ); ?>">&times;</button>
                </div>
                <div class="ph-padding-20px ph-max-height-70vh ph-overflow-y-auto presshub-modal-body">
                    <div id="presshub-provider-discard-notice" class="ph-display-none ph-margin-bottom-15px ph-padding-10px-14px ph-background-fff8e5 ph-border-left-4px-solid-dba617 ph-border-radius-4px presshub-provider-discard-notice">
                        <div class="ph-display-flex ph-align-items-center ph-justify-content-space-between ph-gap-10px">
                            <span><strong><?php echo esc_html__( 'Unsaved changes:', 'presshub-ai-editor' ); ?></strong> <?php echo esc_html__( 'You have unsaved provider changes. Discard them?', 'presshub-ai-editor' ); ?></span>
                            <div class="ph-display-flex ph-gap-8px">
                                <button type="button" class="ph-color-b32d2e button button-link-delete presshub-provider-discard-confirm-btn"><?php echo esc_html__( 'Discard', 'presshub-ai-editor' ); ?></button>
                                <button type="button" class="button button-secondary presshub-provider-discard-cancel-btn"><?php echo esc_html__( 'Keep Editing', 'presshub-ai-editor' ); ?></button>
                            </div>
                        </div>
                    </div>
                    <form id="presshub-provider-form">
                        <input type="hidden" id="provider-form-id" name="id" value="" />

                        <div class="ph-margin-bottom-15px presshub-form-group">
                            <label for="provider-form-template"><strong><?php echo esc_html__( 'Provider Preset Template:', 'presshub-ai-editor' ); ?></strong></label>
                            <select id="provider-form-template" class="ph-margin-top-4px widefat">
                                <option value=""><?php echo esc_html__( '-- Select Template Preset (Auto-fills defaults) --', 'presshub-ai-editor' ); ?></option>
                                <?php foreach ( $templates as $tmpl_key => $tmpl ) : ?>
                                    <option value="<?php echo esc_attr( $tmpl_key ); ?>"><?php echo esc_html( $tmpl['name'] ); ?> (<?php echo esc_html( $tmpl_key ); ?>)</option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description"><?php echo esc_html__( 'Selecting a preset template automatically sets the base URL, default model and tuning parameters.', 'presshub-ai-editor' ); ?></p>
                        </div>

                        <div class="ph-display-flex ph-gap-15px ph-margin-bottom-15px presshub-form-row">
                            <div class="ph-flex-1 presshub-form-group">
                                <label for="provider-form-name"><strong><?php echo esc_html__( 'Display Name:', 'presshub-ai-editor' ); ?></strong></label>
                                <input type="text" id="provider-form-name" name="name" class="ph-margin-top-4px widefat" required placeholder="e.g. OpenAI Production" />
                            </div>
                            <div class="ph-flex-1 presshub-form-group">
                                <label for="provider-form-type"><strong><?php echo esc_html__( 'Provider Type:', 'presshub-ai-editor' ); ?></strong></label>
                                <select id="provider-form-type" name="type" class="ph-margin-top-4px widefat">
                                    <?php foreach ( $templates as $tmpl_key => $tmpl ) : ?>
                                        <option value="<?php echo esc_attr( $tmpl_key ); ?>"><?php echo esc_html( $tmpl['name'] ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="ph-margin-bottom-15px presshub-form-group">
                            <label for="provider-form-base-url"><strong><?php echo esc_html__( 'Base URL / Endpoint:', 'presshub-ai-editor' ); ?></strong></label>
                            <input type="url" id="provider-form-base-url" name="base_url" class="ph-margin-top-4px widefat code" placeholder="https://api.openai.com/v1" />
                        </div>

                        <div class="ph-margin-bottom-15px presshub-form-group">
                            <label for="provider-form-api-key"><strong><?php echo esc_html__( 'API Key / Secret Token:', 'presshub-ai-editor' ); ?></strong></label>
                            <input type="password" id="provider-form-api-key" name="api_key" class="ph-margin-top-4px widefat" autocomplete="new-password" placeholder="<?php echo esc_attr__( 'Enter API Key (or leave blank to preserve saved)', 'presshub-ai-editor' ); ?>" />
                            <p class="description"><?php echo esc_html__( 'Stored securely with autoload disabled. Leave blank when editing to keep current secret.', 'presshub-ai-editor' ); ?></p>
                        </div>

                        <div class="ph-margin-bottom-15px presshub-form-group">
                            <div class="ph-display-flex ph-justify-content-space-between ph-align-items-center ph-margin-bottom-4px">
                                <label for="provider-form-default-model"><strong><?php echo esc_html__( 'Model:', 'presshub-ai-editor' ); ?></strong></label>
                                <label class="ph-font-weight-normal ph-font-size-12px ph-cursor-pointer ph-display-inline-flex ph-align-items-center ph-gap-4px">
                                    <input type="checkbox" id="provider-form-toggle-manual" />
                                    <?php echo esc_html__( 'Enter model manually', 'presshub-ai-editor' ); ?>
                                </label>
                            </div>
                            <div id="provider-model-select-wrap">
                                <div class="ph-display-flex ph-gap-8px ph-align-items-center">
                                    <select id="provider-form-default-model" name="default_model" class="ph-flex-1 ph-margin-0 widefat code"></select>
                                    <button type="button" class="ph-display-inline-flex ph-align-items-center ph-gap-4px ph-white-space-nowrap button button-secondary" id="provider-form-fetch-models">
                                        <span class="ph-font-size-14px ph-width-14px ph-height-14px ph-margin-top-1px dashicons dashicons-update"></span>
                                        <?php echo esc_html__( 'Fetch Models', 'presshub-ai-editor' ); ?>
                                    </button>
                                    <span class="ph-float-none ph-margin-0 spinner" id="provider-form-fetch-spinner" role="status"></span>
                                </div>
                            </div>
                            <div id="provider-model-manual-wrap" class="ph-display-none">
                                <input type="text" id="provider-form-manual-model" class="ph-margin-top-0 widefat code" placeholder="<?php echo esc_attr__( 'e.g. gpt-4o, claude-3-5-sonnet-20241022, fine-tune-xyz', 'presshub-ai-editor' ); ?>" />
                            </div>
                            <input type="hidden" id="provider-form-available-models" name="available_models" value="" />
                            <p class="description"><?php echo esc_html__( 'Select the active model for this provider or fetch latest models directly via the provider API.', 'presshub-ai-editor' ); ?></p>
                        </div>

                        <div class="ph-display-flex ph-gap-15px ph-margin-bottom-15px presshub-form-row">
                            <div class="ph-flex-1 presshub-form-group">
                                <label for="provider-form-temperature"><strong><?php echo esc_html__( 'Temperature (0.0 - 2.0):', 'presshub-ai-editor' ); ?></strong></label>
                                <input type="number" id="provider-form-temperature" name="temperature" class="ph-margin-top-4px widefat" step="0.05" min="0" max="2" value="0.7" />
                            </div>
                            <div class="ph-flex-1 presshub-form-group">
                                <label for="provider-form-max-tokens"><strong><?php echo esc_html__( 'Max Output Tokens:', 'presshub-ai-editor' ); ?></strong></label>
                                <input type="number" id="provider-form-max-tokens" name="max_tokens" class="ph-margin-top-4px widefat" step="100" min="1" max="65536" value="20000" />
                                <p class="ph-margin-top-4px ph-font-size-11px description"><?php echo esc_html__( 'Maximum tokens generated in model responses (completion tokens). Does not limit input prompt tokens.', 'presshub-ai-editor' ); ?></p>
                            </div>
                            <div class="ph-flex-1 presshub-form-group">
                                <label for="provider-form-timeout"><strong><?php echo esc_html__( 'Timeout (seconds):', 'presshub-ai-editor' ); ?></strong></label>
                                <input type="number" id="provider-form-timeout" name="timeout" class="ph-margin-top-4px widefat" min="10" max="300" value="300" />
                            </div>
                        </div>

                        <?php // #309 (E1): kept in the provider's headers; shown only for its type (admin.js). ?>
                        <div class="ph-margin-bottom-15px presshub-form-group presshub-provider-header-field" data-provider-type="openai" hidden>
                            <label for="provider-form-openai-org"><strong><?php echo esc_html__( 'Organization ID (optional):', 'presshub-ai-editor' ); ?></strong></label>
                            <input type="text" id="provider-form-openai-org" name="openai_org" class="ph-margin-top-4px widefat" maxlength="512" autocomplete="off" placeholder="org-..." aria-describedby="provider-form-openai-org-help">
                            <p class="description" id="provider-form-openai-org-help"><?php echo esc_html__( 'Sent as the OpenAI-Organization header, for keys that belong to more than one organization. Leave empty to use the key\'s default organization.', 'presshub-ai-editor' ); ?></p>
                        </div>
                        <div class="ph-margin-bottom-15px presshub-form-group presshub-provider-header-field" data-provider-type="anthropic" hidden>
                            <label for="provider-form-anthropic-version"><strong><?php echo esc_html__( 'API version (optional):', 'presshub-ai-editor' ); ?></strong></label>
                            <input type="text" id="provider-form-anthropic-version" name="anthropic_version" class="ph-margin-top-4px widefat" maxlength="50" autocomplete="off" placeholder="2023-06-01" aria-describedby="provider-form-anthropic-version-help">
                            <p class="description" id="provider-form-anthropic-version-help"><?php echo esc_html__( 'Sent as the anthropic-version header. Default: 2023-06-01.', 'presshub-ai-editor' ); ?></p>
                        </div>

                        <div class="ph-margin-bottom-15px presshub-form-group">
                            <label for="provider-form-headers"><strong><?php echo esc_html__( 'Custom HTTP Headers (JSON optional):', 'presshub-ai-editor' ); ?></strong></label>
                            <textarea id="provider-form-headers" name="headers" class="ph-margin-top-4px widefat code" rows="2" placeholder='{"HTTP-Referer": "https://mysite.com"}'></textarea>
                        </div>

                        <div class="presshub-form-group">
                            <label>
                                <input type="checkbox" id="provider-form-enabled" name="enabled" value="1" checked="checked" />
                                <strong><?php echo esc_html__( 'Enable this provider for module assignment', 'presshub-ai-editor' ); ?></strong>
                            </label>
                        </div>
                    </form>
                    <div id="presshub-provider-form-notice" class="ph-margin-top-10px"></div>
                </div>
                <div class="ph-padding-12px-20px ph-border-top-1px-solid-dcdcde ph-display-flex ph-align-items-center ph-gap-8px presshub-modal-footer">
                    <button type="button" class="button button-secondary" id="presshub-provider-form-test">
                        <span class="ph-vertical-align-middle ph-margin-top-2px dashicons dashicons-update"></span>
                        <?php echo esc_html__( 'Test Connection', 'presshub-ai-editor' ); ?>
                    </button>
                    <div class="ph-margin-left-auto ph-display-flex ph-gap-8px">
                        <button type="button" class="button button-secondary presshub-modal-cancel"><?php echo esc_html__( 'Cancel', 'presshub-ai-editor' ); ?></button>
                        <button type="button" class="button button-primary" id="presshub-provider-form-save"><?php echo esc_html__( 'Save Provider', 'presshub-ai-editor' ); ?></button>
                    </div>
                    <span class="spinner" id="presshub-provider-form-spinner" role="status"></span>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render the Token & Activity Usage Analytics Dashboard.
     */
    /**
     * Translated alignment labels, short (badges) or long (the source form).
     *
     * @return array<string,string>
     */
    public static function alignment_labels( bool $long = false ): array {
        return $long ? [
            'government'     => __( 'Government / pro-government', 'presshub-ai-editor' ),
            'opposition'     => __( 'Opposition-aligned', 'presshub-ai-editor' ),
            'independent'    => __( 'Independent', 'presshub-ai-editor' ),
            'institutional'  => __( 'Institutional (Parliament, Audit Office, courts)', 'presshub-ai-editor' ),
            'social_partner' => __( 'Social partner (unions, employers)', 'presshub-ai-editor' ),
        ] : [
            'government'     => __( 'Pro-government', 'presshub-ai-editor' ),
            'opposition'     => __( 'Opposition', 'presshub-ai-editor' ),
            'independent'    => __( 'Independent', 'presshub-ai-editor' ),
            'institutional'  => __( 'Institutional', 'presshub-ai-editor' ),
            'social_partner' => __( 'Social partner', 'presshub-ai-editor' ),
        ];
    }

    /** Small "Alignment: …" badge for the sources table ('' when not set). */
    public static function alignment_badge_html( string $alignment ): string {
        $alignment = PressHub_AI_Settings_Storage::sanitize_source_alignment( $alignment );
        if ( '' === $alignment ) {
            return '';
        }
        $labels = self::alignment_labels();
        return ' <span class="ph-font-size-11px ph-color-50575e ph-background-f0f0f1 ph-padding-2px-6px ph-border-radius-3px ph-display-inline-block presshub-source-alignment presshub-source-alignment-' . esc_attr( $alignment ) . '">'
            . esc_html( sprintf( /* translators: %s: alignment */ __( 'Alignment: %s', 'presshub-ai-editor' ), $labels[ $alignment ] ) ) . '</span>';
    }

    public function render_token_logs_tab(): void {
        require_once __DIR__ . '/class-token-logger.php';
        ?>
        <div class="presshub-token-dashboard">
            <h2><?php echo esc_html__( 'Token & Activity Analytics Dashboard', 'presshub-ai-editor' ); ?></h2>
            <p><?php echo esc_html__( 'Monitor live token usage, Text-to-Speech character volumes, news crawling metrics, API latencies, and success rates.', 'presshub-ai-editor' ); ?></p>

            <div class="presshub-token-kpis" id="presshub-token-kpis">
                <div class="presshub-kpi-card presshub-kpi-cost">
                    <span class="kpi-title"><?php echo esc_html__( 'Estimated Cost', 'presshub-ai-editor' ); ?></span>
                    <span class="kpi-value" id="kpi-cost-total">-</span>
                    <span class="kpi-subtitle" id="kpi-cost-per-day"><?php echo esc_html__( 'USD, list prices', 'presshub-ai-editor' ); ?></span>
                </div>
                <div class="presshub-kpi-card">
                    <span class="kpi-title"><?php echo esc_html__( 'Total Requests', 'presshub-ai-editor' ); ?></span>
                    <span class="kpi-value" id="kpi-total-requests">-</span>
                    <span class="kpi-subtitle"><?php echo esc_html__( 'API executions', 'presshub-ai-editor' ); ?></span>
                </div>
                <div class="presshub-kpi-card">
                    <span class="kpi-title"><?php echo esc_html__( 'Total Tokens', 'presshub-ai-editor' ); ?></span>
                    <span class="kpi-value" id="kpi-total-tokens">-</span>
                    <span class="kpi-subtitle"><?php echo esc_html__( 'Prompt & completions', 'presshub-ai-editor' ); ?></span>
                </div>
                <div class="presshub-kpi-card">
                    <span class="kpi-title"><?php echo esc_html__( 'TTS Characters', 'presshub-ai-editor' ); ?></span>
                    <span class="kpi-value" id="kpi-tts-chars">-</span>
                    <span class="kpi-subtitle"><?php echo esc_html__( 'Voice audio synthesized', 'presshub-ai-editor' ); ?></span>
                </div>
                <div class="presshub-kpi-card">
                    <span class="kpi-title"><?php echo esc_html__( 'Scraped Articles', 'presshub-ai-editor' ); ?></span>
                    <span class="kpi-value" id="kpi-scraped-articles">-</span>
                    <span class="kpi-subtitle"><?php echo esc_html__( 'Harvested from sources', 'presshub-ai-editor' ); ?></span>
                </div>
                <div class="presshub-kpi-card">
                    <span class="kpi-title"><?php echo esc_html__( 'Success Rate', 'presshub-ai-editor' ); ?></span>
                    <span class="kpi-value" id="kpi-success-rate">100%</span>
                    <span class="kpi-subtitle"><?php echo esc_html__( 'Error-free runs', 'presshub-ai-editor' ); ?></span>
                </div>
            </div>

            <div class="presshub-cost-breakdown ph-margin-top-15px" id="presshub-cost-breakdown">
                <h3><?php echo esc_html__( 'Where the money goes', 'presshub-ai-editor' ); ?></h3>
                <p class="description">
                    <?php
                    echo esc_html( sprintf(
                        /* translators: %s: date of the price list, e.g. 2026-06-02. */
                        __( 'Estimated from the logged tokens, characters and images at Gemini API and Google Cloud TTS list prices (as of %s). Free-tier allowances and credits are not counted, so your Google billing page is the real bill. Covers the selected date range.', 'presshub-ai-editor' ),
                        PressHub_AI_Cost_Estimator::PRICES_AS_OF
                    ) );
                    ?>
                </p>
                <p class="description" id="presshub-cost-notes"></p>
                <div class="ph-display-flex ph-gap-12px ph-flex-wrap-wrap">
                    <div class="ph-flex-1 ph-min-width-200px presshub-table-responsive">
                        <table class="wp-list-table widefat striped presshub-cost-table">
                            <thead>
                                <tr>
                                    <th><?php echo esc_html__( 'Action', 'presshub-ai-editor' ); ?></th>
                                    <th><?php echo esc_html__( 'Calls', 'presshub-ai-editor' ); ?></th>
                                    <th><?php echo esc_html__( 'Cost', 'presshub-ai-editor' ); ?></th>
                                    <th><?php echo esc_html__( 'Per call', 'presshub-ai-editor' ); ?></th>
                                    <th><?php echo esc_html__( 'Share', 'presshub-ai-editor' ); ?></th>
                                </tr>
                            </thead>
                            <tbody id="presshub-cost-by-action"><tr><td colspan="5">-</td></tr></tbody>
                        </table>
                    </div>
                    <div class="ph-flex-1 ph-min-width-200px presshub-table-responsive">
                        <table class="wp-list-table widefat striped presshub-cost-table">
                            <thead>
                                <tr>
                                    <th><?php echo esc_html__( 'Model', 'presshub-ai-editor' ); ?></th>
                                    <th><?php echo esc_html__( 'Calls', 'presshub-ai-editor' ); ?></th>
                                    <th><?php echo esc_html__( 'Cost', 'presshub-ai-editor' ); ?></th>
                                    <th><?php echo esc_html__( 'Per call', 'presshub-ai-editor' ); ?></th>
                                    <th><?php echo esc_html__( 'Share', 'presshub-ai-editor' ); ?></th>
                                </tr>
                            </thead>
                            <tbody id="presshub-cost-by-model"><tr><td colspan="5">-</td></tr></tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="presshub-token-filters">
                <div class="filter-group">
                    <label for="token-filter-range"><?php echo esc_html__( 'Date Range:', 'presshub-ai-editor' ); ?></label>
                    <select id="token-filter-range">
                        <option value="today"><?php echo esc_html__( 'Today', 'presshub-ai-editor' ); ?></option>
                        <option value="7d"><?php echo esc_html__( 'Last 7 Days', 'presshub-ai-editor' ); ?></option>
                        <option value="30d" selected="selected"><?php echo esc_html__( 'Last 30 Days', 'presshub-ai-editor' ); ?></option>
                        <option value="90d"><?php echo esc_html__( 'Last 90 Days', 'presshub-ai-editor' ); ?></option>
                        <option value="all"><?php echo esc_html__( 'All Time', 'presshub-ai-editor' ); ?></option>
                    </select>
                </div>
                <div class="filter-group">
                    <label for="token-filter-action"><?php echo esc_html__( 'Action:', 'presshub-ai-editor' ); ?></label>
                    <select id="token-filter-action">
                        <option value=""><?php echo esc_html__( 'All Actions', 'presshub-ai-editor' ); ?></option>
                        <?php foreach ( ( class_exists( 'PressHub_AI_Token_Logger' ) ? PressHub_AI_Token_Logger::filter_options() : [] ) as $presshub_action => $presshub_label ) : ?>
                            <option value="<?php echo esc_attr( $presshub_action ); ?>"><?php echo esc_html( $presshub_label ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-group">
                    <label for="token-filter-provider"><?php echo esc_html__( 'Provider:', 'presshub-ai-editor' ); ?></label>
                    <select id="token-filter-provider">
                        <option value=""><?php echo esc_html__( 'All Providers', 'presshub-ai-editor' ); ?></option>
                        <option value="openai">OpenAI</option>
                        <option value="anthropic">Anthropic</option>
                        <option value="gemini">Gemini</option>
                        <option value="google_cloud_tts">Google Cloud TTS</option>
                        <option value="groq">Groq</option>
                        <option value="mistral">Mistral</option>
                        <option value="deepseek">DeepSeek</option>
                        <option value="ollama_local">Ollama / Local</option>
                        <option value="scraper">Web Scraper</option>
                    </select>
                </div>
                <div class="filter-group">
                    <label for="token-filter-status"><?php echo esc_html__( 'Status:', 'presshub-ai-editor' ); ?></label>
                    <select id="token-filter-status">
                        <option value=""><?php echo esc_html__( 'All Statuses', 'presshub-ai-editor' ); ?></option>
                        <option value="success"><?php echo esc_html__( 'Success', 'presshub-ai-editor' ); ?></option>
                        <option value="error"><?php echo esc_html__( 'Error', 'presshub-ai-editor' ); ?></option>
                    </select>
                </div>
                <div class="filter-group">
                    <label for="token-filter-method"><?php echo esc_html__( 'Method:', 'presshub-ai-editor' ); ?></label>
                    <select id="token-filter-method">
                        <option value=""><?php echo esc_html__( 'All methods', 'presshub-ai-editor' ); ?></option>
                        <option value="standard"><?php echo esc_html__( 'Standard', 'presshub-ai-editor' ); ?></option>
                        <option value="flex"><?php echo esc_html__( 'Flex', 'presshub-ai-editor' ); ?></option>
                        <option value="batch"><?php echo esc_html__( 'Batch', 'presshub-ai-editor' ); ?></option>
                    </select>
                </div>
                <div class="ph-flex-1 filter-group filter-search">
                    <label for="token-filter-search"><?php echo esc_html__( 'Search:', 'presshub-ai-editor' ); ?></label>
                    <input type="text" id="token-filter-search" placeholder="<?php echo esc_attr__( 'Search model, action, metadata...', 'presshub-ai-editor' ); ?>" />
                </div>
                <div class="ph-display-flex ph-gap-6px ph-align-items-flex-end filter-actions">
                    <button type="button" class="button button-secondary" id="token-filter-refresh"><?php echo esc_html__( 'Filter', 'presshub-ai-editor' ); ?></button>
                    <button type="button" class="button button-secondary" id="token-export-csv"><?php echo esc_html__( 'Export CSV', 'presshub-ai-editor' ); ?></button>
                    <button type="button" class="button button-link-delete" id="token-clear-logs"><?php echo esc_html__( 'Clear Logs', 'presshub-ai-editor' ); ?></button>
                    <span class="spinner" id="token-logs-spinner" role="status"></span>
                </div>
            </div>

            <div class="ph-margin-top-15px presshub-table-responsive">
                <table class="wp-list-table widefat fixed striped presshub-token-table">
                    <thead>
                        <tr>
                            <th class="ph-width-140px"><?php echo esc_html__( 'Date / Time', 'presshub-ai-editor' ); ?></th>
                            <th class="ph-width-130px"><?php echo esc_html__( 'Action', 'presshub-ai-editor' ); ?></th>
                            <th class="ph-width-110px"><?php echo esc_html__( 'Provider', 'presshub-ai-editor' ); ?></th>
                            <th class="ph-width-140px"><?php echo esc_html__( 'Model', 'presshub-ai-editor' ); ?></th>
                            <th class="ph-width-90px"><?php echo esc_html__( 'Method', 'presshub-ai-editor' ); ?></th>
                            <th><?php echo esc_html__( 'Tokens / Metrics', 'presshub-ai-editor' ); ?></th>
                            <th class="ph-width-90px"><?php echo esc_html__( 'Est. cost', 'presshub-ai-editor' ); ?></th>
                            <th class="ph-width-90px"><?php echo esc_html__( 'Latency', 'presshub-ai-editor' ); ?></th>
                            <th class="ph-width-90px"><?php echo esc_html__( 'Status', 'presshub-ai-editor' ); ?></th>
                            <th class="ph-width-80px"><?php echo esc_html__( 'Details', 'presshub-ai-editor' ); ?></th>
                        </tr>
                    </thead>
                    <tbody id="presshub-token-logs-tbody">
                        <tr><td colspan="10" class="ph-text-align-center ph-padding-20px"><?php echo esc_html__( 'Loading token usage logs...', 'presshub-ai-editor' ); ?></td></tr>
                    </tbody>
                </table>
            </div>

            <div class="ph-display-flex ph-justify-content-space-between ph-align-items-center ph-margin-top-12px presshub-pagination-wrap" id="presshub-token-pagination">
                <span class="pagination-info" id="token-pagination-info"><?php echo esc_html__( 'Showing 0 items', 'presshub-ai-editor' ); ?></span>
                <div class="ph-display-flex ph-gap-8px pagination-buttons">
                    <button type="button" class="button button-secondary" id="token-page-prev" disabled="disabled">&laquo; <?php echo esc_html__( 'Previous', 'presshub-ai-editor' ); ?></button>
                    <span id="token-page-current" class="ph-display-flex ph-align-items-center ph-font-weight-600">1 / 1</span>
                    <button type="button" class="button button-secondary" id="token-page-next" disabled="disabled"><?php echo esc_html__( 'Next', 'presshub-ai-editor' ); ?> &raquo;</button>
                </div>
            </div>

            <?php $this->render_audit_trail_section(); ?>
        </div>
        <?php
        $this->render_log_details_modal();
    }

    /**
     * Render the Configuration & Provider Audit Trail section.
     */
    public function render_audit_trail_section(): void {
        ?>
        <hr class="ph-margin-35px-0-25px ph-border-0 ph-border-top-1px-solid-ccd0d4">

        <div class="presshub-audit-dashboard" id="presshub-audit-dashboard">
            <h2><?php echo esc_html__( 'Configuration & Provider Audit Trail', 'presshub-ai-editor' ); ?></h2>
            <p><?php echo esc_html__( 'Track and audit mutations to AI providers, news sources, and settings with actor details, timestamps, and sanitized changes.', 'presshub-ai-editor' ); ?></p>

            <div class="ph-display-flex ph-gap-12px ph-flex-wrap-wrap ph-align-items-flex-end ph-margin-bottom-15px presshub-token-filters presshub-audit-filters">
                <div class="filter-group">
                    <label for="audit-filter-event"><?php echo esc_html__( 'Event Type:', 'presshub-ai-editor' ); ?></label>
                    <select id="audit-filter-event">
                        <option value=""><?php echo esc_html__( 'All Events', 'presshub-ai-editor' ); ?></option>
                        <option value="settings_saved"><?php echo esc_html__( 'Settings Saved', 'presshub-ai-editor' ); ?></option>
                        <option value="provider_added"><?php echo esc_html__( 'Provider Added', 'presshub-ai-editor' ); ?></option>
                        <option value="provider_updated"><?php echo esc_html__( 'Provider Updated', 'presshub-ai-editor' ); ?></option>
                        <option value="provider_deleted"><?php echo esc_html__( 'Provider Deleted', 'presshub-ai-editor' ); ?></option>
                        <option value="provider_toggled"><?php echo esc_html__( 'Provider Toggled', 'presshub-ai-editor' ); ?></option>
                        <option value="news_source_added"><?php echo esc_html__( 'News Source Added', 'presshub-ai-editor' ); ?></option>
                        <option value="news_source_updated"><?php echo esc_html__( 'News Source Updated', 'presshub-ai-editor' ); ?></option>
                        <option value="news_source_deleted"><?php echo esc_html__( 'News Source Deleted', 'presshub-ai-editor' ); ?></option>
                        <option value="news_source_toggled"><?php echo esc_html__( 'News Source Toggled', 'presshub-ai-editor' ); ?></option>
                        <option value="logs_exported"><?php echo esc_html__( 'Logs & Diagnostics Exported', 'presshub-ai-editor' ); ?></option>
                        <option value="logs_export_refused"><?php echo esc_html__( 'Logs & Diagnostics Export Refused', 'presshub-ai-editor' ); ?></option>
                    </select>
                </div>
                <div class="filter-group">
                    <label for="audit-filter-entity"><?php echo esc_html__( 'Entity Type:', 'presshub-ai-editor' ); ?></label>
                    <select id="audit-filter-entity">
                        <option value=""><?php echo esc_html__( 'All Entities', 'presshub-ai-editor' ); ?></option>
                        <option value="provider"><?php echo esc_html__( 'AI Provider', 'presshub-ai-editor' ); ?></option>
                        <option value="settings"><?php echo esc_html__( 'Settings', 'presshub-ai-editor' ); ?></option>
                        <option value="news_source"><?php echo esc_html__( 'News Source', 'presshub-ai-editor' ); ?></option>
                    </select>
                </div>
                <div class="ph-flex-1 ph-min-width-200px filter-group filter-search">
                    <label for="audit-filter-search"><?php echo esc_html__( 'Search:', 'presshub-ai-editor' ); ?></label>
                    <input type="text" id="audit-filter-search" placeholder="<?php echo esc_attr__( 'Search actor, entity, details...', 'presshub-ai-editor' ); ?>" />
                </div>
                <div class="ph-display-flex ph-gap-6px ph-align-items-flex-end filter-actions">
                    <button type="button" class="button button-secondary" id="audit-filter-refresh"><?php echo esc_html__( 'Filter', 'presshub-ai-editor' ); ?></button>
                    <button type="button" class="button button-secondary" id="audit-export-csv"><?php echo esc_html__( 'Export CSV', 'presshub-ai-editor' ); ?></button>
                    <button type="button" class="button button-link-delete" id="audit-clear-logs"><?php echo esc_html__( 'Clear Audit Logs', 'presshub-ai-editor' ); ?></button>
                    <span class="spinner" id="audit-logs-spinner" role="status"></span>
                </div>
            </div>

            <div class="ph-margin-top-15px presshub-table-responsive">
                <table class="wp-list-table widefat fixed striped presshub-audit-table">
                    <thead>
                        <tr>
                            <th class="ph-width-140px"><?php echo esc_html__( 'Date / Time', 'presshub-ai-editor' ); ?></th>
                            <th class="ph-width-120px"><?php echo esc_html__( 'Actor', 'presshub-ai-editor' ); ?></th>
                            <th class="ph-width-150px"><?php echo esc_html__( 'Event Type', 'presshub-ai-editor' ); ?></th>
                            <th class="ph-width-110px"><?php echo esc_html__( 'Entity Type', 'presshub-ai-editor' ); ?></th>
                            <th class="ph-width-140px"><?php echo esc_html__( 'Entity ID', 'presshub-ai-editor' ); ?></th>
                            <th><?php echo esc_html__( 'Changes & Details Summary', 'presshub-ai-editor' ); ?></th>
                            <th class="ph-width-110px"><?php echo esc_html__( 'IP Address', 'presshub-ai-editor' ); ?></th>
                        </tr>
                    </thead>
                    <tbody id="presshub-audit-logs-tbody">
                        <tr><td colspan="7" class="ph-text-align-center ph-padding-20px"><?php echo esc_html__( 'Loading configuration audit logs...', 'presshub-ai-editor' ); ?></td></tr>
                    </tbody>
                </table>
            </div>

            <div class="ph-display-flex ph-justify-content-space-between ph-align-items-center ph-margin-top-12px presshub-pagination-wrap" id="presshub-audit-pagination">
                <span class="pagination-info" id="audit-pagination-info"><?php echo esc_html__( 'Showing 0 items', 'presshub-ai-editor' ); ?></span>
                <div class="ph-display-flex ph-gap-8px pagination-buttons">
                    <button type="button" class="button button-secondary" id="audit-page-prev" disabled="disabled">&laquo; <?php echo esc_html__( 'Previous', 'presshub-ai-editor' ); ?></button>
                    <span id="audit-page-current" class="ph-display-flex ph-align-items-center ph-font-weight-600">1 / 1</span>
                    <button type="button" class="button button-secondary" id="audit-page-next" disabled="disabled"><?php echo esc_html__( 'Next', 'presshub-ai-editor' ); ?> &raquo;</button>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render the Request Log & Error Details modal.
     */
    public function render_log_details_modal(): void {
        ?>
        <div id="presshub-log-details-modal" class="ph-display-none presshub-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="presshub-log-details-modal-title">
            <div class="ph-max-width-650px ph-width-95pct presshub-modal">
                <div class="ph-display-flex ph-justify-content-space-between ph-align-items-center ph-padding-14px-20px ph-border-bottom-1px-solid-dcdcde presshub-modal-header">
                    <h2 id="presshub-log-details-modal-title" class="ph-margin-0 ph-font-size-16px"><?php echo esc_html__( 'Request Log & Error Details', 'presshub-ai-editor' ); ?></h2>
                    <button type="button" class="ph-background-none ph-border-none ph-font-size-20px ph-cursor-pointer ph-color-666 presshub-modal-close" aria-label="<?php echo esc_attr__( 'Close', 'presshub-ai-editor' ); ?>">&times;</button>
                </div>
                <div class="ph-padding-20px ph-max-height-70vh ph-overflow-y-auto presshub-modal-body">
                    <div class="ph-display-grid ph-grid-template-columns-1fr-1fr ph-gap-12px ph-margin-bottom-16px ph-font-size-13px presshub-log-info-grid">
                        <div>
                            <strong><?php echo esc_html__( 'Timestamp:', 'presshub-ai-editor' ); ?></strong>
                            <div id="log-detail-timestamp" class="ph-color-555 ph-margin-top-2px">-</div>
                        </div>
                        <div>
                            <strong><?php echo esc_html__( 'Status:', 'presshub-ai-editor' ); ?></strong>
                            <div id="log-detail-status" class="ph-margin-top-2px">-</div>
                        </div>
                        <div>
                            <strong><?php echo esc_html__( 'Action:', 'presshub-ai-editor' ); ?></strong>
                            <div id="log-detail-action" class="ph-color-555 ph-margin-top-2px">-</div>
                        </div>
                        <div>
                            <strong><?php echo esc_html__( 'Provider:', 'presshub-ai-editor' ); ?></strong>
                            <div id="log-detail-provider" class="ph-color-555 ph-margin-top-2px">-</div>
                        </div>
                        <div>
                            <strong><?php echo esc_html__( 'Model:', 'presshub-ai-editor' ); ?></strong>
                            <div id="log-detail-model" class="ph-color-555 ph-margin-top-2px"><code class="ph-font-size-12px">-</code></div>
                        </div>
                        <div>
                            <strong><?php echo esc_html__( 'Method:', 'presshub-ai-editor' ); ?></strong>
                            <div id="log-detail-method" class="ph-color-555 ph-margin-top-2px">-</div>
                        </div>
                        <div>
                            <strong><?php echo esc_html__( 'Duration:', 'presshub-ai-editor' ); ?></strong>
                            <div id="log-detail-duration" class="ph-color-555 ph-margin-top-2px">-</div>
                        </div>
                        <div class="ph-grid-column-span-2">
                            <strong><?php echo esc_html__( 'Tokens / Metrics:', 'presshub-ai-editor' ); ?></strong>
                            <div id="log-detail-metrics" class="ph-color-555 ph-margin-top-2px">-</div>
                        </div>
                    </div>

                    <div id="presshub-log-error-container" class="ph-display-none ph-margin-bottom-16px">
                        <div class="ph-display-flex ph-justify-content-space-between ph-align-items-center ph-margin-bottom-6px">
                            <strong class="ph-color-d63638"><?php echo esc_html__( 'Error Message / Diagnostics:', 'presshub-ai-editor' ); ?></strong>
                            <button type="button" class="ph-display-inline-flex ph-align-items-center ph-gap-4px button button-small" id="presshub-copy-log-error">
                                <span class="ph-font-size-14px ph-width-14px ph-height-14px dashicons dashicons-clipboard"></span>
                                <span class="copy-btn-text"><?php echo esc_html__( 'Copy Error', 'presshub-ai-editor' ); ?></span>
                            </button>
                        </div>
                        <pre id="log-detail-error" class="ph-background-fcf0f1 ph-border-1px-solid-f5c6cb ph-color-721c24 ph-padding-10px ph-border-radius-4px ph-font-size-12px ph-white-space-pre-wrap ph-word-break-break-word ph-max-height-180px ph-overflow-y-auto ph-margin-0"></pre>
                    </div>

                    <div id="presshub-log-metadata-container" class="ph-display-none ph-margin-bottom-10px">
                        <strong><?php echo esc_html__( 'Additional Metadata:', 'presshub-ai-editor' ); ?></strong>
                        <pre id="log-detail-metadata" class="ph-background-f6f7f7 ph-border-1px-solid-dcdcde ph-color-333 ph-padding-10px ph-border-radius-4px ph-font-size-11px ph-white-space-pre-wrap ph-word-break-break-word ph-max-height-180px ph-overflow-y-auto ph-margin-top-6px"></pre>
                    </div>
                </div>
                <div class="ph-padding-12px-20px ph-border-top-1px-solid-dcdcde ph-display-flex ph-justify-content-flex-end presshub-modal-footer">
                    <button type="button" class="button button-secondary presshub-modal-close"><?php echo esc_html__( 'Close', 'presshub-ai-editor' ); ?></button>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * P1/P9: add a help tab to the settings screen. Uses the WP_Screen
     * method when available (real WP); falls back to the global
     * add_help_tab() shim in the unit-test harness.
     */
    private function register_help_tab(): void {
        $args = [
            'id'      => 'presshub-ai-help',
            'title'   => __( 'PressHub AI Help', 'presshub-ai-editor' ),
            'content' => '<p>' . __( 'PressHub AI settings: choose a provider under General, then configure the per-provider model and tuning under Providers. Keys are shown masked — only the last 4 characters are displayed; leave a key field empty to keep the saved key. Rate Limits caps per-user AI costs.', 'presshub-ai-editor' ) . '</p>',
        ];
        if ( function_exists( 'get_current_screen' ) ) {
            $screen = get_current_screen();
            if ( $screen && is_object( $screen ) && method_exists( $screen, 'add_help_tab' ) ) {
                $screen->add_help_tab( $args );
                return;
            }
        }
        if ( function_exists( 'add_help_tab' ) ) {
            add_help_tab( $args );
        }
    }

    // ------------------------------------------------------------------
    // Section descriptions & renderers.
    // ------------------------------------------------------------------

    public function render_section_with_fields( string $section_id, string $title ) {
        if ( '' !== $title ) {
            echo '<h2 id="wp-settings-section-' . esc_attr( $section_id ) . '">' . esc_html( $title ) . '</h2>';
        }
        $callback_suffix = str_replace( 'presshub_ai_', '', $section_id );
        $callback = [ $this, 'render_' . $callback_suffix . '_section' ];
        if ( is_callable( $callback ) ) {
            call_user_func( $callback );
        }
        echo '<table class="form-table" role="presentation"><tbody>';
        if ( function_exists( 'do_settings_fields' ) ) {
            do_settings_fields( 'presshub-ai', $section_id );
        }
        echo '</tbody></table>';
    }

    public function render_github_section() {
        echo '<p>' . esc_html__( 'Configure GitHub Personal Access Token for private repository plugin updates and release tracking.', 'presshub-ai-editor' ) . '</p>';
    }

    public function render_rate_limits_section() {
        echo '<p>' . esc_html__( 'Cap the AI endpoints so a single user cannot rack up unbounded API costs. Disabled by default — opt-in only.', 'presshub-ai-editor' ) . '</p>';
    }

    public function render_logging_section() {
        echo '<p>' . sprintf(
            /* translators: 1: the constant to define, 2: the file it goes in */
            esc_html__( 'Configure diagnostic logging verbosity, prompt/response exchange recording, speech synthesis payload captures and how long logs are kept. Logs live in a protected folder (wp-content/uploads/presshub-ai/ by default) with random file names, and can be reviewed or downloaded in the Diagnostic Inspector below. To keep them outside the web root, define %1$s in %2$s.', 'presshub-ai-editor' ),
            '<code>PRESSHUB_AI_LOG_DIR</code>',
            '<code>wp-config.php</code>'
        ) . '</p>';
        if ( class_exists( 'PressHub_AI_Log_Exposure_Check' ) ) {
            PressHub_AI_Log_Exposure_Check::render_panel();
        }
    }

    public function render_social_section() {
        echo '<p>' . esc_html__( 'Controls automatic OpenGraph (Facebook, LinkedIn, Discord), Twitter Cards (X), meta description tags, and title length optimization (<= 60 chars) to prevent broken cards and truncated snippets on social media.', 'presshub-ai-editor' ) . '</p>';
    }

    // ------------------------------------------------------------------
    // Field renderers.
    // ------------------------------------------------------------------

    /**
     * 1.2.4: fetch source URLs server-side before prompting. Models cannot
     * browse URLs, so each source URL in the draft request is fetched and
     * its article text is injected into the prompt (class-url-fetcher.php).
     */
    public function render_fetch_urls_field() {
        $enabled = get_option( 'presshub_ai_fetch_urls', '1' ) === '1';
        ?>
        <label for="presshub_ai_fetch_urls">
            <input type="checkbox" name="presshub_ai_fetch_urls" id="presshub_ai_fetch_urls" value="1" <?php echo $enabled ? 'checked="checked"' : ''; ?> />
            <?php echo esc_html__( 'Fetch and extract source URLs server-side before prompting (recommended — models cannot browse web pages).', 'presshub-ai-editor' ); ?>
        </label>
        <?php
    }

    /**
     * 1.2.5: prompt inspection toggle ("Raw debug dump: prompts" since #233, "Raw debug dump (developer use)" since #140; generation
     * records already keep this information for editors). Writes the exact SYSTEM and USER
     * prompts to the protected log folder (prompts channel) in JSONL format.
     */
    public function render_debug_prompts_field() {
        $option  = 'presshub_ai_debug_prompts';
        $enabled = PressHub_AI_Settings_Storage::get_debug_prompts();
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
        <label for="presshub_ai_debug_prompts">
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="presshub_ai_debug_prompts" value="1" <?php checked( true, $enabled ); ?> />
            <?php echo esc_html__( 'Append every SYSTEM and USER prompt exchange to the protected log folder (prompts channel) as structured JSONL.', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description">
            <?php echo esc_html__( 'Raw debug dump for developers. Generation records already keep every prompt, response, setting and usage figure for editors, so leave this off unless you need the raw file. Captures complete system instructions, user inputs, model configuration, response completions, and trace IDs. Disable in production to conserve storage.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_github_token_field() {
        $saved = (string) get_option( 'presshub_ai_github_token', '' );
        PressHub_Secret_Field::render( [
            'name'        => 'presshub_ai_github_token',
            'masked'      => '' !== $saved ? self::mask_key( $saved ) : '',
            'remove_name' => 'presshub_ai_remove_github_token',
            'describedby' => 'presshub_ai_github_token-desc',
        ] );
        ?>
        <p class="description" id="presshub_ai_github_token-desc"><?php echo esc_html__( 'Needed only when the plugin repository on GitHub is private, so that updates can be downloaded.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_rate_limit_enabled_field() {
        $option = 'presshub_ai_rate_limit_enabled';
        $value  = (int) get_option( $option, 0 );
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
        <label>
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="1" <?php echo $value ? 'checked="checked"' : ''; ?> />
            <?php echo esc_html__( 'Throttle AI actions when a user exceeds the configured budget', 'presshub-ai-editor' ); ?>
        </label>
        <?php
    }

    public function render_rate_limit_per_hour_field() {
        $option = 'presshub_ai_rate_limit_per_hour';
        $value  = (int) get_option( $option, 30 );
        ?>
        <input type="number" min="1" max="10000" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Maximum number of AI actions (draft, review, chat, research) a single user may make within the window. Defaults to 30.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_rate_limit_window_seconds_field() {
        $option = 'presshub_ai_rate_limit_window_seconds';
        $value  = (int) get_option( $option, 3600 );
        ?>
        <input type="number" min="1" max="86400" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Length of the rolling window in seconds. Defaults to 3600 (1 hour).', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_research_retention_days_field() {
        $option  = 'presshub_ai_research_retention_days';
        $default = class_exists( 'PressHub_AI_Research_Cleanup' )
            ? PressHub_AI_Research_Cleanup::DEFAULT_RETENTION_DAYS
            : 30;
        $value   = (int) get_option( $option, $default );
        ?>
        <input type="number" min="1" max="3650" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'How long completed or failed research logs are kept before the daily cleanup deletes them. Defaults to 30 days.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #476 S3: retention window for stored orchestrator tool results. */
    public function render_research_orchestrator_result_retention_days_field() {
        $option = 'presshub_ai_research_orchestrator_result_retention_days';
        $value  = PressHub_AI_Settings_Storage::get_research_orchestrator_result_retention_days();
        ?>
        <input type="number" min="1" max="365" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'How long stored Research Orchestrator tool summaries and full payloads are kept before the daily cleanup prunes them (1 to 365 days). Default: 30 days. Deleting a post removes its stored results immediately.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_generation_record_retention_days_field() {
        $option = 'presshub_ai_generation_record_retention_days';
        $value  = PressHub_AI_Settings_Storage::get_generation_record_retention_days();
        ?>
        <input type="number" min="7" max="365" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'How long to keep generation records (prompts, settings, inputs and responses for each briefing and podcast generation). 7–365 days, default 90.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_log_file_retention_days_field() {
        $option = 'presshub_ai_log_file_retention_days';
        $value  = PressHub_AI_Settings_Storage::get_log_file_retention_days();
        ?>
        <input type="number" min="1" max="90" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'How long rotated log files (application, prompt and TTS logs) are kept before the daily cleanup deletes them. 1-90 days, default 14.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_token_log_retention_days_field() {
        $option = 'presshub_ai_token_log_retention_days';
        $value  = PressHub_AI_Settings_Storage::get_token_log_retention_days();
        ?>
        <input type="number" min="7" max="365" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'How long token usage rows are kept before the daily cleanup deletes them. 7-365 days, default 60.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_backup_keep_field() {
        $option = 'presshub_ai_backup_keep';
        $value  = PressHub_AI_Settings_Storage::get_backup_keep();
        ?>
        <input type="number" min="1" max="20" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'How many backups PressHub keeps. One is taken before every PressHub update (see PressHub → Backups); older ones are deleted. 1-20, default 5.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_audit_log_retention_days_field() {
        $option = 'presshub_ai_audit_log_retention_days';
        $value  = PressHub_AI_Settings_Storage::get_audit_log_retention_days();
        ?>
        <input type="number" min="30" max="730" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'How long audit trail rows are kept before the daily cleanup deletes them. 30-730 days, default 90.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_log_level_field() {
        $option   = 'presshub_ai_log_level';
        $selected = class_exists( 'PressHub_AI_Logger' ) ? PressHub_AI_Logger::get_configured_level() : 'INFO';
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>">
            <option value="DEBUG" <?php echo 'DEBUG' === $selected ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'DEBUG (Verbose: all API payloads, scheduling, turns & HTTP)', 'presshub-ai-editor' ); ?></option>
            <option value="INFO" <?php echo 'INFO' === $selected ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'INFO (Standard: milestones, settings updates, jobs)', 'presshub-ai-editor' ); ?></option>
            <option value="WARNING" <?php echo 'WARNING' === $selected ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'WARNING (Only warnings & failures)', 'presshub-ai-editor' ); ?></option>
            <option value="ERROR" <?php echo 'ERROR' === $selected ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'ERROR (Only critical failures)', 'presshub-ai-editor' ); ?></option>
            <option value="OFF" <?php echo 'OFF' === $selected ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'OFF (Disable file logging)', 'presshub-ai-editor' ); ?></option>
        </select>
        <p class="description"><?php echo esc_html__( 'Control verbosity of the internal diagnostic log file (stored at the protected log folder (app channel)). When not set explicitly, the default is DEBUG if WP_DEBUG is on and INFO otherwise. Prompt debugging no longer changes the log level.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_sources_field() {
        $option  = 'presshub_ai_briefing_sources';
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( $option, 'options' );
        }
        $sources      = PressHub_AI_Settings_Storage::get_briefing_sources();
        $total_count  = count( $sources );
        $active_count = count( array_filter( $sources, function( $s ) { return ! empty( $s['enabled'] ); } ) );
        ?>
        <div class="presshub-sources-manager-wrap" id="presshub-sources-manager-wrap">
            <input type="hidden" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( wp_json_encode( $sources, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); ?>" />
            
            <div class="ph-display-flex ph-justify-content-space-between ph-align-items-center ph-margin-bottom-12px ph-flex-wrap-wrap ph-gap-10px presshub-sources-toolbar">
                <div class="ph-display-flex ph-align-items-center ph-gap-8px">
                    <span id="presshub-sources-count-badge" class="presshub-badge">
                        <?php echo sprintf( /* translators: 1: total count, 2: active count. */ esc_html__( '%1$d Sources (%2$d Active)', 'presshub-ai-editor' ), absint( $total_count ), absint( $active_count ) ); ?>
                    </span>
                    <label for="presshub-sources-type-filter" class="screen-reader-text"><?php echo esc_html__( 'Show sources of type', 'presshub-ai-editor' ); ?></label>
                    <select id="presshub-sources-type-filter" class="presshub-sources-type-filter presshub-no-dirty">
                        <?php foreach ( self::source_type_filter_options( $sources ) as $group_label => $options ) : ?>
                            <?php if ( '' !== $group_label ) : ?><optgroup label="<?php echo esc_attr( $group_label ); ?>"><?php endif; ?>
                            <?php foreach ( $options as $value => $label ) : ?>
                                <option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
                            <?php endforeach; ?>
                            <?php if ( '' !== $group_label ) : ?></optgroup><?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                    <span class="ph-color-646970 ph-font-size-12px">
                        <?php echo esc_html__( 'Configure editorial outlets, RSS feeds, and multi-modal streams for daily morning harvesting.', 'presshub-ai-editor' ); ?>
                    </span>
                </div>
                <div class="ph-display-flex ph-gap-8px">
                    <button type="button" class="button" id="presshub-bulk-import-sources-btn">
                        <span class="ph-vertical-align-text-bottom ph-margin-right-4px dashicons dashicons-list-view"></span><?php echo esc_html__( 'Bulk Import', 'presshub-ai-editor' ); ?>
                    </button>
                    <button type="button" class="button button-primary" id="presshub-add-source-btn">
                        <span class="ph-vertical-align-text-bottom ph-margin-right-4px dashicons dashicons-plus-alt2"></span><?php echo esc_html__( 'Add News Source', 'presshub-ai-editor' ); ?>
                    </button>
                </div>
            </div>

            <div class="presshub-table-responsive presshub-sources-table-wrap">
                <table class="wp-list-table widefat fixed striped presshub-sources-table" id="presshub-sources-table">
                    <thead>
                        <tr>
                            <th scope="col" class="ph-width-80px ph-text-align-center"><?php echo esc_html__( 'Status', 'presshub-ai-editor' ); ?></th>
                            <th scope="col" class="ph-width-170px"><?php echo esc_html__( 'Source Name', 'presshub-ai-editor' ); ?></th>
                            <th scope="col"><?php echo esc_html__( 'URL / Feed', 'presshub-ai-editor' ); ?></th>
                            <th scope="col" class="ph-width-180px"><?php echo esc_html__( 'Media Type', 'presshub-ai-editor' ); ?></th>
                            <th scope="col" class="ph-width-140px"><?php echo esc_html__( 'Category / Notes', 'presshub-ai-editor' ); ?></th>
                            <th scope="col" class="ph-width-170px ph-text-align-right"><?php echo esc_html__( 'Actions', 'presshub-ai-editor' ); ?></th>
                        </tr>
                    </thead>
                    <tbody id="presshub-sources-tbody">
                        <?php
                        if ( empty( $sources ) ) {
                            echo '<tr class="presshub-sources-empty-row"><td colspan="6" class="ph-text-align-center ph-color-646970 ph-padding-20px">' . esc_html__( 'No news sources configured yet. Click "Add News Source" to add one.', 'presshub-ai-editor' ) . '</td></tr>';
                        } else {
                            foreach ( $sources as $source ) {
                                echo $this->render_source_row( $source ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                            }
                        }
                        ?>
                    </tbody>
                </table>
            </div>
            <p class="ph-margin-top-8px description">
                <?php echo esc_html__( 'Active text/RSS sources are crawled every morning during the harvest window. Multi-modal (video/audio) sources are preserved for upcoming ingestion pipelines.', 'presshub-ai-editor' ); ?>
                <strong><?php echo esc_html__( 'Changes to this list are stored only when you click "Save Daily Briefing Settings".', 'presshub-ai-editor' ); ?></strong>
            </p>
        </div>
        <?php
    }

    /**
     * Source type groups for the sources list filter (2.108.0): web (news
     * websites and RSS), social (X, TikTok, Facebook) and media (video and
     * audio). A type not listed here counts as media.
     */
    public static function source_type_group( string $type ): string {
        if ( in_array( $type, [ 'text_news', 'rss_feed', 'document_portal' ], true ) ) {
            return 'web';
        }
        if ( 0 === strpos( $type, 'social_' ) ) {
            return 'social';
        }
        return 'media';
    }

    /**
     * Options of the sources list type filter, grouped for <optgroup>, with
     * how many sources each matches. Values: '' (all), 'group:<group>' or a
     * single type key. The page script keeps the counts current.
     *
     * @param array $sources Normalized sources.
     * @return array<string, array<string, string>> Group label => [ value => label ].
     */
    public static function source_type_filter_options( array $sources ): array {
        $types       = PressHub_AI_Settings_Storage::get_supported_media_types();
        $type_counts = [];
        $grp_counts  = [ 'web' => 0, 'social' => 0, 'media' => 0 ];
        foreach ( $sources as $src ) {
            $t = (string) ( $src['type'] ?? 'text_news' );
            $type_counts[ $t ] = ( $type_counts[ $t ] ?? 0 ) + 1;
            $grp_counts[ self::source_type_group( $t ) ]++;
        }
        /* translators: 1: filter label, 2: number of sources. */
        $fmt    = __( '%1$s (%2$d)', 'presshub-ai-editor' );
        $groups = [
            'web'    => __( 'News websites & RSS', 'presshub-ai-editor' ),
            'social' => __( 'Social media', 'presshub-ai-editor' ),
            'media'  => __( 'Video & audio', 'presshub-ai-editor' ),
        ];
        $top = [ '' => sprintf( $fmt, __( 'All types', 'presshub-ai-editor' ), count( $sources ) ) ];
        foreach ( $groups as $g => $label ) {
            $top[ 'group:' . $g ] = sprintf( $fmt, $label, $grp_counts[ $g ] );
        }
        $single = [];
        foreach ( $types as $key => $meta ) {
            $single[ $key ] = sprintf( $fmt, (string) ( $meta['label'] ?? $key ), $type_counts[ $key ] ?? 0 );
        }
        return [
            ''                                     => $top,
            __( 'One type', 'presshub-ai-editor' ) => $single,
        ];
    }

    /**
     * Render a single row of the News Sources table.
     *
     * @param array $source Source configuration array.
     * @return string HTML table row.
     */
    public function render_source_row( array $source ): string {
        $id           = esc_attr( $source['id'] ?? '' );
        $name         = esc_html( $source['name'] ?? '' );
        $url          = esc_url( $source['url'] ?? '' );
        $type         = esc_attr( $source['type'] ?? 'text_news' );
        $enabled      = ! empty( $source['enabled'] );
        $category     = esc_html( $source['category'] ?? 'General' );
        $notes        = esc_html( $source['notes'] ?? '' );
        $max_articles = isset( $source['max_articles'] ) ? max( 1, min( 30, (int) $source['max_articles'] ) ) : 5;

        $types_info = PressHub_AI_Settings_Storage::get_supported_media_types();
        $type_meta  = $types_info[ $type ] ?? $types_info['text_news'];

        $status_class = $enabled ? 'pill-active' : 'pill-inactive';
        $status_text  = $enabled ? __( 'Active', 'presshub-ai-editor' ) : __( 'Disabled', 'presshub-ai-editor' );
        $toggle_title = $enabled ? __( 'Click to disable source', 'presshub-ai-editor' ) : __( 'Click to enable source', 'presshub-ai-editor' );

        $badge_class = $type_meta['badge_class'] ?? 'badge-active';
        $icon_class  = $type_meta['icon'] ?? 'dashicons-admin-site-alt3';
        $type_label  = $type_meta['label'] ?? $type;

        $json_data = esc_attr( wp_json_encode( $source ) );

        $html  = '<tr class="presshub-source-row ' . ( $enabled ? '' : 'is-disabled' ) . '" data-id="' . $id . '" data-type="' . $type . '" data-source="' . $json_data . '">';
        $html .= '<td class="ph-text-align-center ph-vertical-align-middle">';
        $html .= '<button type="button" class="presshub-source-toggle-status presshub-status-pill ' . $status_class . '" title="' . esc_attr( $toggle_title ) . '" data-id="' . $id . '">';
        $html .= esc_html( $status_text );
        $html .= '</button>';
        $html .= '</td>';

        $html .= '<td class="ph-vertical-align-middle">';
        $html .= '<strong class="presshub-source-name">' . $name . '</strong>';
        if ( '' !== $notes ) {
            $html .= '<div class="ph-color-646970 ph-font-size-11px ph-margin-top-2px presshub-source-subnote">' . $notes . '</div>';
        }
        $html .= '</td>';

        $html .= '<td class="ph-vertical-align-middle">';
        $html .= '<a href="' . $url . '" target="_blank" rel="noopener noreferrer" class="ph-word-break-break-all presshub-source-url code">' . esc_html( $url ) . ' <span class="ph-font-size-12px ph-width-12px ph-height-12px ph-text-decoration-none ph-vertical-align-middle dashicons dashicons-external"></span></a>';
        $html .= '</td>';

        $html .= '<td class="ph-vertical-align-middle">';
        $html .= '<span class="presshub-media-badge ' . esc_attr( $badge_class ) . '">';
        $html .= '<span class="ph-font-size-14px ph-width-14px ph-height-14px ph-margin-right-4px ph-vertical-align-middle dashicons ' . esc_attr( $icon_class ) . '"></span>';
        $html .= esc_html( $type_label );
        $html .= '</span>';
        $html .= '</td>';

        $html .= '<td class="ph-vertical-align-middle">';
        $html .= '<span class="presshub-category-pill">' . $category . '</span>';
        $priority = PressHub_AI_Settings_Storage::sanitize_source_priority( $source['priority'] ?? PressHub_AI_Settings_Storage::SOURCE_PRIORITY_DEFAULT );
        $html .= '<div class="ph-margin-top-4px"><span class="ph-font-size-11px ph-color-50575e ph-background-f0f0f1 ph-padding-2px-6px ph-border-radius-3px ph-display-inline-block presshub-source-quota">' . sprintf( /* translators: %d: max articles. */ esc_html__( 'Quota: %d articles', 'presshub-ai-editor' ), $max_articles ) . '</span>'
            . ' <span class="ph-font-size-11px ph-color-50575e ph-background-f0f0f1 ph-padding-2px-6px ph-border-radius-3px ph-display-inline-block presshub-source-priority">' . sprintf( /* translators: %d: priority. */ esc_html__( 'Priority: %d/5', 'presshub-ai-editor' ), $priority ) . '</span>'
            . self::alignment_badge_html( (string) ( $source['alignment'] ?? '' ) ) . '</div>';
        $html .= '</td>';

        $html .= '<td class="ph-text-align-right ph-vertical-align-middle">';
        $html .= '<div class="ph-display-flex ph-gap-6px ph-justify-content-flex-end presshub-source-actions">';
        $html .= '<button type="button" class="button button-small presshub-source-test-btn" data-url="' . $url . '" data-type="' . $type . '" title="' . esc_attr__( 'Test connectivity', 'presshub-ai-editor' ) . '">';
        $html .= '<span class="ph-font-size-14px ph-width-14px ph-height-14px ph-vertical-align-text-top dashicons dashicons-networking"></span> ' . esc_html__( 'Test', 'presshub-ai-editor' );
        $html .= '</button>';
        $html .= '<button type="button" class="button button-small presshub-source-edit-btn" data-id="' . $id . '" title="' . esc_attr__( 'Edit source', 'presshub-ai-editor' ) . '">';
        $html .= '<span class="ph-font-size-14px ph-width-14px ph-height-14px ph-vertical-align-text-top dashicons dashicons-edit"></span> ' . esc_html__( 'Edit', 'presshub-ai-editor' );
        $html .= '</button>';
        $html .= '<button type="button" class="ph-color-b32d2e button button-small presshub-source-delete-btn" data-id="' . $id . '" title="' . esc_attr__( 'Delete source', 'presshub-ai-editor' ) . '">';
        $html .= '<span class="ph-font-size-14px ph-width-14px ph-height-14px ph-vertical-align-text-top dashicons dashicons-trash"></span>';
        $html .= '</button>';
        $html .= '</div>';
        $html .= '</td>';

        $html .= '</tr>';
        return $html;
    }

    /**
     * Render the Add/Edit News Source modal dialog.
     */
    public function render_source_modal(): void {
        $types = PressHub_AI_Settings_Storage::get_supported_media_types();
        ?>
        <div id="presshub-source-modal" class="ph-display-none presshub-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="presshub-source-modal-title">
            <div class="presshub-modal presshub-source-modal-content">
                <div class="ph-display-flex ph-justify-content-space-between ph-align-items-center ph-padding-14px-20px ph-border-bottom-1px-solid-dcdcde presshub-modal-header">
                    <h2 id="presshub-source-modal-title" class="ph-margin-0 ph-font-size-16px"><?php echo esc_html__( 'Add News Source', 'presshub-ai-editor' ); ?></h2>
                    <button type="button" class="ph-background-none ph-border-none ph-font-size-20px ph-cursor-pointer ph-color-666 presshub-modal-close" aria-label="<?php echo esc_attr__( 'Close', 'presshub-ai-editor' ); ?>">&times;</button>
                </div>
                <div class="ph-padding-20px ph-max-height-70vh ph-overflow-y-auto presshub-modal-body">
                    <form id="presshub-source-form">
                        <input type="hidden" id="source-form-id" name="id" value="" />
                        
                        <div class="ph-display-flex ph-gap-15px ph-margin-bottom-15px presshub-form-row">
                            <div class="ph-flex-1 presshub-form-group">
                                <label for="source-form-name"><strong><?php echo esc_html__( 'Source Name:', 'presshub-ai-editor' ); ?> <span class="ph-color-red">*</span></strong></label>
                                <input type="text" id="source-form-name" name="name" class="ph-margin-top-4px widefat" required placeholder="<?php echo esc_attr__( 'e.g. Η Καθημερινή', 'presshub-ai-editor' ); ?>" />
                            </div>
                            <div class="ph-flex-1 presshub-form-group">
                                <label for="source-form-type"><strong><?php echo esc_html__( 'Media Type:', 'presshub-ai-editor' ); ?></strong></label>
                                <select id="source-form-type" name="type" class="ph-margin-top-4px widefat">
                                    <?php foreach ( $types as $t_key => $t_info ) : ?>
                                        <option value="<?php echo esc_attr( $t_key ); ?>">
                                             <?php echo esc_html( $t_info['label'] ); ?> <?php echo $t_info['active'] ? esc_html__( '[Active Harvester]', 'presshub-ai-editor' ) : esc_html__( '[Planned Multi-Modal]', 'presshub-ai-editor' ); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="ph-margin-bottom-15px presshub-form-group">
                            <label for="source-form-url"><strong><?php echo esc_html__( 'Source URL / RSS Feed:', 'presshub-ai-editor' ); ?> <span class="ph-color-red">*</span></strong></label>
                            <input type="url" id="source-form-url" name="url" class="ph-margin-top-4px widefat code" required placeholder="https://www.kathimerini.gr" />
                            <p class="description"><?php echo esc_html__( 'Homepage URL or direct RSS/Atom feed URL to scrape for daily news articles.', 'presshub-ai-editor' ); ?></p>
                        </div>

                        <div class="ph-display-flex ph-gap-15px ph-margin-bottom-15px presshub-form-row">
                            <div class="ph-flex-1 presshub-form-group">
                                <label for="source-form-category"><strong><?php echo esc_html__( 'Category / Beat:', 'presshub-ai-editor' ); ?></strong></label>
                                <input type="text" id="source-form-category" name="category" class="ph-margin-top-4px widefat" placeholder="<?php echo esc_attr__( 'e.g. General, Economy, Tech', 'presshub-ai-editor' ); ?>" />
                            </div>
                            <div class="ph-flex-1 presshub-form-group">
                                <label for="source-form-max-articles"><strong><?php esc_html_e( 'Max Articles to Harvest', 'presshub-ai-editor' ); ?></strong></label>
                                <input type="number" id="source-form-max-articles" name="max_articles" min="1" max="30" value="5" class="ph-margin-top-4px widefat" />
                                <p class="description"><?php esc_html_e( 'Maximum top news articles to scrape from this source during each daily briefing harvest (1–30, default: 5).', 'presshub-ai-editor' ); ?></p>
                            </div>
                            <div class="ph-flex-1 presshub-form-group">
                                <label for="source-form-priority"><strong><?php esc_html_e( 'Priority', 'presshub-ai-editor' ); ?></strong></label>
                                <select id="source-form-priority" name="priority" class="ph-margin-top-4px widefat">
                                    <option value="5"><?php esc_html_e( '5 – Highest', 'presshub-ai-editor' ); ?></option>
                                    <option value="4"><?php esc_html_e( '4 – High', 'presshub-ai-editor' ); ?></option>
                                    <option value="3" selected="selected"><?php esc_html_e( '3 – Normal', 'presshub-ai-editor' ); ?></option>
                                    <option value="2"><?php esc_html_e( '2 – Low', 'presshub-ai-editor' ); ?></option>
                                    <option value="1"><?php esc_html_e( '1 – Lowest', 'presshub-ai-editor' ); ?></option>
                                </select>
                                <p class="description"><?php esc_html_e( 'Higher-priority sources are kept first when the pool is larger than the curation limit, and the AI prefers them for lead stories.', 'presshub-ai-editor' ); ?></p>
                            </div>
                            <div class="ph-flex-1 presshub-form-group">
                                <label for="source-form-alignment"><strong><?php esc_html_e( 'Alignment', 'presshub-ai-editor' ); ?></strong></label>
                                <select id="source-form-alignment" name="alignment" class="ph-margin-top-4px widefat">
                                    <option value=""><?php esc_html_e( 'Not set', 'presshub-ai-editor' ); ?></option>
                                    <?php foreach ( self::alignment_labels( true ) as $alignment_key => $alignment_label ) : ?>
                                        <option value="<?php echo esc_attr( $alignment_key ); ?>"><?php echo esc_html( $alignment_label ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description"><?php esc_html_e( 'Whose side this source usually reflects. The AI attributes claims from aligned sources and looks for the other side; the Hub warns when the pool has only one side.', 'presshub-ai-editor' ); ?></p>
                            </div>
                        </div>

                        <div class="ph-margin-bottom-15px presshub-form-group">
                            <label class="ph-display-flex ph-align-items-center ph-gap-8px ph-cursor-pointer ph-margin-0">
                                <input type="checkbox" id="source-form-enabled" name="enabled" value="1" checked="checked" />
                                <strong><?php echo esc_html__( 'Enable in Daily Harvest', 'presshub-ai-editor' ); ?></strong>
                            </label>
                        </div>

                        <div class="ph-margin-bottom-15px presshub-form-group">
                            <label for="source-form-notes"><strong><?php echo esc_html__( 'Editorial Notes:', 'presshub-ai-editor' ); ?></strong></label>
                            <textarea id="source-form-notes" name="notes" class="ph-margin-top-4px widefat" rows="2" placeholder="<?php echo esc_attr__( 'Optional editorial notes or scraping context...', 'presshub-ai-editor' ); ?>"></textarea>
                        </div>

                        <div id="presshub-source-form-notice" class="ph-display-none ph-margin-top-10px"></div>
                    </form>
                </div>
                <div class="ph-display-flex ph-justify-content-space-between ph-align-items-center ph-padding-14px-20px ph-border-top-1px-solid-dcdcde ph-background-f6f7f7 presshub-modal-actions">
                    <div>
                        <button type="button" id="presshub-source-form-test" class="button button-secondary">
                            <span class="ph-vertical-align-text-bottom ph-margin-right-2px dashicons dashicons-networking"></span> <?php echo esc_html__( 'Test Connection', 'presshub-ai-editor' ); ?>
                        </button>
                        <span id="presshub-source-form-spinner" class="ph-float-none ph-margin-0-0-0-6px spinner" role="status"><span class="screen-reader-text"></span></span>
                    </div>
                    <div class="ph-display-flex ph-gap-8px">
                        <button type="button" class="button button-secondary presshub-modal-cancel"><?php echo esc_html__( 'Cancel', 'presshub-ai-editor' ); ?></button>
                        <button type="button" id="presshub-source-form-save" class="button button-primary"><?php echo esc_html__( 'Save Source', 'presshub-ai-editor' ); ?></button>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render the modal for pasting a newline-delimited list of news source URLs.
     *
     * Supports three paste shapes per non-empty line:
     *   - "Name | URL" (pipe-delimited)
     *   - "Name,URL"   (CSV-style)
     *   - bare URL     (https?://...)
     *
     * Optional defaults (media type, category, max articles, enabled)
     * are applied to every successfully imported source.
     */
    public function render_bulk_sources_modal(): void {
        $types = PressHub_AI_Settings_Storage::get_supported_media_types();
        ?>
        <div id="presshub-bulk-import-modal" class="ph-display-none presshub-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="presshub-bulk-import-modal-title">
            <div class="presshub-modal presshub-bulk-import-modal-content">
                <div class="ph-display-flex ph-justify-content-space-between ph-align-items-center ph-padding-14px-20px ph-border-bottom-1px-solid-dcdcde presshub-modal-header">
                    <h2 id="presshub-bulk-import-modal-title" class="ph-margin-0 ph-font-size-16px"><?php echo esc_html__( 'Bulk Import News Sources', 'presshub-ai-editor' ); ?></h2>
                    <button type="button" class="ph-background-none ph-border-none ph-font-size-20px ph-cursor-pointer ph-color-666 presshub-modal-close" aria-label="<?php echo esc_attr__( 'Close', 'presshub-ai-editor' ); ?>">&times;</button>
                </div>
                <div class="ph-padding-20px ph-max-height-70vh ph-overflow-y-auto presshub-modal-body">
                    <p class="ph-margin-top-0 description">
                        <?php echo esc_html__( 'Paste up to 100 news sources, one per line. Each line may use "Name | URL", "Name, URL", "Name: URL" or just the URL, and may start with a bullet or number. https:// is added when a line gives only the site address (e.g. "Yenidüzen: yeniduzen.com"). Names are optional; if omitted, the source hostname is used.', 'presshub-ai-editor' ); ?>
                    </p>

                    <form id="presshub-bulk-import-form">
                        <div class="ph-margin-bottom-15px presshub-form-group">
                            <label for="presshub-bulk-import-urls"><strong><?php echo esc_html__( 'URLs:', 'presshub-ai-editor' ); ?></strong></label>
                            <textarea id="presshub-bulk-import-urls" name="urls" rows="10" class="ph-margin-top-4px ph-font-family-monospace widefat code" placeholder="Η Καθημερινή | https://www.kathimerini.gr&#10;https://www.naftemporiki.gr&#10;CNN,https://www.cnn.com&#10;Yenidüzen: yeniduzen.com"></textarea>
                        </div>

                        <fieldset class="ph-border-1px-solid-dcdcde ph-padding-12px-14px ph-margin-bottom-12px ph-border-radius-4px">
                            <legend class="ph-font-weight-600 ph-padding-0-6px"><?php echo esc_html__( 'Defaults applied to every imported source:', 'presshub-ai-editor' ); ?></legend>

                            <div class="ph-display-flex ph-gap-15px ph-margin-bottom-12px presshub-form-row">
                                <div class="ph-flex-1 presshub-form-group">
                                    <label for="presshub-bulk-import-type"><strong><?php echo esc_html__( 'Media Type:', 'presshub-ai-editor' ); ?></strong></label>
                                    <select id="presshub-bulk-import-type" name="type" class="ph-margin-top-4px widefat">
                                        <?php foreach ( $types as $t_key => $t_info ) : ?>
                                            <option value="<?php echo esc_attr( $t_key ); ?>" <?php selected( 'text_news', $t_key ); ?>>
                                                <?php echo esc_html( $t_info['label'] ); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="ph-flex-1 presshub-form-group">
                                    <label for="presshub-bulk-import-category"><strong><?php echo esc_html__( 'Category:', 'presshub-ai-editor' ); ?></strong></label>
                                    <input type="text" id="presshub-bulk-import-category" name="category" class="ph-margin-top-4px widefat" value="General" placeholder="<?php echo esc_attr__( 'e.g. General, Economy', 'presshub-ai-editor' ); ?>" />
                                </div>
                                <div class="ph-flex-1 presshub-form-group">
                                    <label for="presshub-bulk-import-max-articles"><strong><?php esc_html_e( 'Max Articles:', 'presshub-ai-editor' ); ?></strong></label>
                                    <input type="number" id="presshub-bulk-import-max-articles" name="max_articles" min="1" max="30" value="5" class="ph-margin-top-4px widefat" />
                                </div>
                            </div>

                            <div class="presshub-form-group">
                                <label class="ph-display-flex ph-align-items-center ph-gap-8px ph-cursor-pointer ph-margin-0">
                                    <input type="checkbox" id="presshub-bulk-import-enabled" name="enabled" value="1" checked="checked" />
                                    <strong><?php echo esc_html__( 'Enable in Daily Harvest', 'presshub-ai-editor' ); ?></strong>
                                </label>
                            </div>
                        </fieldset>

                        <div id="presshub-bulk-import-notice" class="ph-display-none ph-margin-top-10px"></div>
                    </form>
                </div>
                <div class="ph-display-flex ph-justify-content-space-between ph-align-items-center ph-padding-14px-20px ph-border-top-1px-solid-dcdcde ph-background-f6f7f7 presshub-modal-actions">
                    <div class="ph-color-646970 ph-font-size-12px">
                        <?php echo esc_html__( 'Duplicates (matching URLs already configured) are skipped silently.', 'presshub-ai-editor' ); ?>
                    </div>
                    <div class="ph-display-flex ph-gap-8px ph-align-items-center">
                        <span id="presshub-bulk-import-spinner" class="ph-float-none ph-margin-0 spinner" role="status"><span class="screen-reader-text"></span></span>
                        <button type="button" class="button button-secondary presshub-modal-cancel"><?php echo esc_html__( 'Cancel', 'presshub-ai-editor' ); ?></button>
                        <button type="button" id="presshub-bulk-import-submit" class="button button-primary">
                            <span class="ph-vertical-align-text-bottom ph-margin-right-4px dashicons dashicons-upload"></span><?php echo esc_html__( 'Import Sources', 'presshub-ai-editor' ); ?>
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    public function render_briefing_schedule_enabled_field() {
        $option = 'presshub_ai_briefing_schedule_enabled';
        $value  = PressHub_AI_Settings_Storage::get_briefing_schedule_enabled();

        $next_harvest  = function_exists( 'wp_next_scheduled' ) ? wp_next_scheduled( 'presshub_daily_news_harvest' ) : false;
        $next_generate = function_exists( 'wp_next_scheduled' ) ? wp_next_scheduled( 'presshub_daily_news_generate' ) : false;
        $cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
        ?>
        <label>
            <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="1" <?php checked( 1, $value ); ?> />
            <?php echo esc_html__( 'Enable automated morning news harvesting and podcast generation crons.', 'presshub-ai-editor' ); ?>
        </label>
        <div class="ph-margin-top-8px ph-font-size-13px ph-color-555">
            <?php if ( $value ) : ?>
                <div class="ph-margin-bottom-4px">
                    <strong><?php echo esc_html__( 'Status:', 'presshub-ai-editor' ); ?></strong>
                    <?php if ( $next_harvest ) : ?>
                        <span class="ph-color-46b450 ph-font-weight-600">&#10003; <?php echo esc_html__( 'Harvest:', 'presshub-ai-editor' ); ?></span>
                        <code><?php echo esc_html( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i:s T', $next_harvest ) : date( 'Y-m-d H:i:s', $next_harvest ) ); ?></code>
                    <?php else : ?>
                        <span class="ph-color-dc3232 ph-font-weight-600">&#10007; <?php echo esc_html__( 'Harvest not in cron queue.', 'presshub-ai-editor' ); ?></span>
                    <?php endif; ?>
                    &nbsp;|&nbsp;
                    <?php if ( $next_generate ) : ?>
                        <span class="ph-color-46b450 ph-font-weight-600">&#10003; <?php echo esc_html__( 'Generation:', 'presshub-ai-editor' ); ?></span>
                        <code><?php echo esc_html( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i:s T', $next_generate ) : date( 'Y-m-d H:i:s', $next_generate ) ); ?></code>
                    <?php else : ?>
                        <span class="ph-color-dc3232 ph-font-weight-600">&#10007; <?php echo esc_html__( 'Generation not in cron queue.', 'presshub-ai-editor' ); ?></span>
                    <?php endif; ?>
                </div>
                <?php if ( $cron_disabled ) : ?>
                    <div class="ph-margin-top-6px ph-padding-6px-10px ph-background-fff8e5 ph-border-left-4px-solid-ffb900 ph-color-613e00">
                        <strong><?php echo esc_html__( 'Notice:', 'presshub-ai-editor' ); ?></strong>
                        <?php echo esc_html__( 'DISABLE_WP_CRON is enabled on your site. Automated jobs will only run if a system cron (e.g. crontab) executes wp-cron.php or WP-CLI.', 'presshub-ai-editor' ); ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    public function render_briefing_harvest_time_field() {
        $option = 'presshub_ai_briefing_harvest_time';
        $value  = (string) get_option( $option, PressHub_AI_Settings_Migration::default_briefing_harvest_time() );
        ?>
        <input type="time" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" />
        <p class="description"><?php echo esc_html__( 'Time when morning Greek news sources are scraped and snapshot saved. Default 06:30.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_generation_time_field() {
        $option = 'presshub_ai_briefing_generation_time';
        $value  = (string) get_option( $option, PressHub_AI_Settings_Migration::default_briefing_generation_time() );
        ?>
        <input type="time" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" />
        <p class="description"><?php echo esc_html__( 'Time when text story curation and podcast synthesis are triggered. Default 07:15.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_noon_schedule_enabled_field() {
        $option = 'presshub_ai_briefing_noon_schedule_enabled';
        $value  = PressHub_AI_Settings_Storage::get_briefing_noon_schedule_enabled();

        $next_harvest  = function_exists( 'wp_next_scheduled' ) ? wp_next_scheduled( 'presshub_noon_news_harvest' ) : false;
        $next_generate = function_exists( 'wp_next_scheduled' ) ? wp_next_scheduled( 'presshub_noon_news_generate' ) : false;
        $cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
        ?>
        <label>
            <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="1" <?php checked( 1, $value ); ?> />
            <?php echo esc_html__( 'Enable automated noon news harvesting and podcast generation crons.', 'presshub-ai-editor' ); ?>
        </label>
        <div class="ph-margin-top-8px ph-font-size-13px ph-color-555">
            <?php if ( $value ) : ?>
                <div class="ph-margin-bottom-4px">
                    <strong><?php echo esc_html__( 'Status:', 'presshub-ai-editor' ); ?></strong>
                    <?php if ( $next_harvest ) : ?>
                        <span class="ph-color-46b450 ph-font-weight-600">&#10003; <?php echo esc_html__( 'Harvest:', 'presshub-ai-editor' ); ?></span>
                        <code><?php echo esc_html( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i:s T', $next_harvest ) : date( 'Y-m-d H:i:s', $next_harvest ) ); ?></code>
                    <?php else : ?>
                        <span class="ph-color-dc3232 ph-font-weight-600">&#10007; <?php echo esc_html__( 'Harvest not in cron queue.', 'presshub-ai-editor' ); ?></span>
                    <?php endif; ?>
                    &nbsp;|&nbsp;
                    <?php if ( $next_generate ) : ?>
                        <span class="ph-color-46b450 ph-font-weight-600">&#10003; <?php echo esc_html__( 'Generation:', 'presshub-ai-editor' ); ?></span>
                        <code><?php echo esc_html( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i:s T', $next_generate ) : date( 'Y-m-d H:i:s', $next_generate ) ); ?></code>
                    <?php else : ?>
                        <span class="ph-color-dc3232 ph-font-weight-600">&#10007; <?php echo esc_html__( 'Generation not in cron queue.', 'presshub-ai-editor' ); ?></span>
                    <?php endif; ?>
                </div>
                <?php if ( $cron_disabled ) : ?>
                    <div class="ph-margin-top-6px ph-padding-6px-10px ph-background-fff8e5 ph-border-left-4px-solid-ffb900 ph-color-613e00">
                        <strong><?php echo esc_html__( 'Notice:', 'presshub-ai-editor' ); ?></strong>
                        <?php echo esc_html__( 'DISABLE_WP_CRON is enabled on your site. Automated jobs will only run if a system cron (e.g. crontab) executes wp-cron.php or WP-CLI.', 'presshub-ai-editor' ); ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    public function render_briefing_noon_harvest_time_field() {
        $option = 'presshub_ai_briefing_noon_harvest_time';
        $value  = PressHub_AI_Settings_Storage::get_briefing_noon_harvest_time();
        ?>
        <input type="time" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" />
        <p class="description"><?php echo esc_html__( 'Time when noon Greek news sources are scraped and noon snapshot saved. Default 12:30.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_noon_generation_time_field() {
        $option = 'presshub_ai_briefing_noon_generation_time';
        $value  = PressHub_AI_Settings_Storage::get_briefing_noon_generation_time();
        ?>
        <input type="time" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" />
        <p class="description"><?php echo esc_html__( 'Time when noon text story curation and podcast synthesis are triggered. Default 13:00.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_harvest_time_budget_field() {
        $option = 'presshub_ai_harvest_time_budget';
        $value  = (int) get_option( $option, 60 );
        if ( $value < 10 || $value > 900 ) {
            $value = 60;
        }
        ?>
        <input type="number" min="10" max="900" step="15" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Maximum execution time in seconds allocated for crawling news sources and extracting articles during each briefing cycle (10 to 900 seconds / 15 minutes). Default: 60s.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /**
     * 2.93.0: the daily dossier rows (Daily Briefing → Sources & harvesting).
     */
    public function render_dossier_rows() {
        $on      = PressHub_AI_Settings_Storage::get_dossier_enabled();
        $numbers = [
            'presshub_ai_dossier_update_minutes'     => [ __( 'Dossier update interval (minutes)', 'presshub-ai-editor' ), PressHub_AI_Settings_Storage::get_dossier_update_minutes(), 0, 240, 5, __( 'At most one dossier update from new posts of the monitored accounts in this many minutes (0 to 240). 0 updates the dossier only at harvests and before each brief. Default: 30.', 'presshub-ai-editor' ) ],
            'presshub_ai_dossier_max_items'          => [ __( 'Dossier items per update', 'presshub-ai-editor' ), PressHub_AI_Settings_Storage::get_dossier_max_items(), 10, 400, 10, __( 'How many new pool items (articles, press releases, posts) one dossier build or update reads (10 to 400). The rest go into the next update a minute later. Default: 150.', 'presshub-ai-editor' ) ],
            'presshub_ai_dossier_max_chars_per_item' => [ __( 'Dossier characters per item', 'presshub-ai-editor' ), PressHub_AI_Settings_Storage::get_dossier_max_chars_per_item(), 500, 20000, 500, __( 'Characters of each pool item the dossier call reads (500 to 20000). A longer item is cut, and the cut is listed in its generation record. Default: 4000.', 'presshub-ai-editor' ) ],
            'presshub_ai_dossier_prompt_chars'       => [ __( 'Dossier characters for podcast and shorts', 'presshub-ai-editor' ), PressHub_AI_Settings_Storage::get_dossier_prompt_chars(), 2000, 200000, 1000, __( 'Characters of the dossier added to the podcast script and shorts prompts, most important stories first (2000 to 200000). A cut is listed in the generation record. Default: 40000.', 'presshub-ai-editor' ) ],
        ];
        ?>
                            <tr>
                                <th scope="row"><label for="presshub_ai_dossier_enabled"><?php echo esc_html__( 'Daily dossier', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <label for="presshub_ai_dossier_enabled">
                                        <input type="checkbox" name="presshub_ai_dossier_enabled" id="presshub_ai_dossier_enabled" value="1" <?php checked( true, $on ); ?> />
                                        <?php echo esc_html__( 'Write the brief, podcast and shorts from an internal daily dossier', 'presshub-ai-editor' ); ?>
                                    </label>
                                    <p class="description"><?php echo esc_html__( 'After the morning harvest, one AI call (the Daily dossier model in AI models; empty = same as the Briefing curator) writes an internal dossier of the day\'s stories with their facts, verbatim quotes and sources, and updates it as later harvests and posts of monitored accounts arrive. The written brief, the podcast script and the shorts are then written from it. Never published; see it on the Briefing Hub. Default: off.', 'presshub-ai-editor' ); ?></p>
                                    <?php echo $this->model_line( 'daily_dossier' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in feature_line(). ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_memory_bridge_enabled"><?php echo esc_html__( 'Long-term memory (Hindsight)', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <label for="presshub_ai_memory_bridge_enabled">
                                        <input type="checkbox" name="presshub_ai_memory_bridge_enabled" id="presshub_ai_memory_bridge_enabled" value="1" <?php checked( 1, (int) get_option( 'presshub_ai_memory_bridge_enabled', 0 ) ); ?> />
                                        <?php echo esc_html__( 'Store dossier stories in Hindsight and recall older coverage', 'presshub-ai-editor' ); ?>
                                    </label>
                                    <p class="description"><?php echo esc_html__( 'Each dossier story is stored in Hindsight on the worker\'s server, and the dossier updates, the podcast script and the shorts get what PressHub reported on the same stories more than 7 days earlier, as background. The worker carries the traffic, so the server needs no inbound access. Needs the daily dossier. Default: off.', 'presshub-ai-editor' ); ?></p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="presshub_ai_memory_bridge_mission"><?php echo esc_html__( 'What long-term memory keeps', 'presshub-ai-editor' ); ?></label></th>
                                <td>
                                    <textarea name="presshub_ai_memory_bridge_mission" id="presshub_ai_memory_bridge_mission" rows="3" class="large-text" maxlength="1000"><?php echo esc_textarea( PressHub_AI_Settings_Storage::get_memory_bridge_mission() ); ?></textarea>
                                    <p class="description"><?php echo esc_html__( 'Hindsight reads every stored story with a small AI model and keeps short dated facts from it. This text tells that model what this memory is for, so it knows what to keep: a topic it leaves out is skipped. The worker sends it to Hindsight with its next memory job. A change applies to stories stored from then on; facts already stored stay as they are. Empty uses the default.', 'presshub-ai-editor' ); ?></p>
                                </td>
                            </tr>
        <?php foreach ( $numbers as $option => $row ) : ?>
                            <tr>
                                <th scope="row"><label for="<?php echo esc_attr( $option ); ?>"><?php echo esc_html( $row[0] ); ?></label></th>
                                <td>
                                    <input type="number" min="<?php echo (int) $row[2]; ?>" max="<?php echo (int) $row[3]; ?>" step="<?php echo (int) $row[4]; ?>" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $row[1] ); ?>" class="small-text" />
                                    <p class="description"><?php echo esc_html( $row[5] ); ?></p>
                                </td>
                            </tr>
        <?php endforeach; ?>
        <?php
    }

    /**
     * Issue #61 — Settings-First: maximum number of harvested articles
     * forwarded to the Daily Briefing curation LLM. The News Pool Inspector
     * still shows every harvested article; only the first N (by snapshot
     * order) are included in the curation prompt.
     */
    public function render_curation_max_articles_field() {
        $option = 'presshub_ai_curation_max_articles';
        $value  = PressHub_AI_Settings_Storage::get_curation_max_articles();
        ?>
        <input type="number" min="1" max="200" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Upper bound on the number of harvested articles forwarded to the Daily Briefing curation LLM. The News Pool Inspector still shows every harvested article; only the first N (by snapshot order) are included in the curation prompt. Range: 1 to 200. Default: 40.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /**
     * Issue #61 — Settings-First: per-article body character cap inside the
     * curation prompt. Articles longer than this are truncated with the
     * "…[περικομμένο]" marker. The wide upper bound supports very large
     * context models (Gemini Pro 1M, Claude Sonnet 4.5).
     */
    public function render_curation_max_chars_per_article_field() {
        $option = 'presshub_ai_curation_max_chars_per_article';
        $value  = PressHub_AI_Settings_Storage::get_curation_max_chars_per_article();
        ?>
        <input type="number" min="100" max="400000" step="500" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Per-article body character cap inside the curation prompt. Articles longer than this are truncated with the "…[περικομμένο]" marker. Range: 100 to 400,000. Default: 3000.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_text_preset_field() {
        $option   = 'presshub_ai_briefing_text_preset';
        $selected = (string) get_option( $option, '' );
        $presets  = class_exists( 'PressHub_AI_Preset_Store' ) ? PressHub_AI_Preset_Store::get_plugin_defaults() : [];
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>">
            <option value="" <?php echo '' === $selected ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'Standard Editorial (Default)', 'presshub-ai-editor' ); ?></option>
            <?php foreach ( $presets as $preset ) : ?>
                <?php if ( ! empty( $preset['enabled'] ) ) : ?>
                    <option value="<?php echo esc_attr( $preset['slug'] ); ?>" <?php echo $selected === $preset['slug'] ? 'selected="selected"' : ''; ?>>
                        <?php echo esc_html( $preset['name'] ); ?> (<?php echo esc_html( $preset['slug'] ); ?>)
                    </option>
                <?php endif; ?>
            <?php endforeach; ?>
        </select>
        <p class="description"><?php echo esc_html__( 'Instruction preset applied to the morning text briefing curation agent.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /**
     * Temperature and timeout rows for one Daily Briefing model block (#233).
     * Both may be left empty, which keeps the provider's own value.
     *
     * @param string $module Option infix, e.g. "briefing_text".
     * @param string $role   Role label shown to editors, e.g. "Curator".
     */
    /**
     * The import forms live outside the settings form (forms can't nest); the
     * controls inside the Diagnostics section point at them with form="…".
     */
    public function render_transfer_forms() {
        if ( ! class_exists( 'PressHub_Settings_Transfer' ) ) {
            return;
        }
        $nonce = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( PressHub_Settings_Transfer::NONCE, '_wpnonce', true, false ) : '';
        $post  = admin_url( 'admin-post.php' );
        ?>
        <form id="presshub-settings-import-form" method="post" action="<?php echo esc_attr( $post ); ?>" enctype="multipart/form-data">
            <input type="hidden" name="action" value="<?php echo esc_attr( PressHub_Settings_Transfer::PREVIEW_ACTION ); ?>" />
            <?php echo $nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core nonce markup. ?>
        </form>
        <form id="presshub-settings-apply-form" method="post" action="<?php echo esc_attr( $post ); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr( PressHub_Settings_Transfer::APPLY_ACTION ); ?>" />
            <?php echo $nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core nonce markup. ?>
        </form>
        <?php
    }

    /**
     * Advanced & System → Diagnostics (#233): settings export / import and the
     * list of settings scheduled for removal.
     */
    public function render_diagnostics_section() {
        $T       = 'PressHub_Settings_Transfer';
        $unused  = class_exists( 'PressHub_Settings_Registry' ) ? PressHub_Settings_Registry::unused() : [];
        $pending = class_exists( $T ) ? $T::pending() : null;
        $state   = isset( $_GET['presshub_import'] ) ? sanitize_key( wp_unslash( $_GET['presshub_import'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- display only.
        ?>
        <h2 id="presshub-diagnostics"><?php echo esc_html__( 'Diagnostics', 'presshub-ai-editor' ); ?></h2>

        <h3><?php echo esc_html__( 'Export and import settings', 'presshub-ai-editor' ); ?></h3>
        <p class="description"><?php echo esc_html__( 'Download every PressHub setting (every Settings section) as a JSON file before a big change, and import it to go back. API keys, tokens and passwords are never written to the file; it lists them by name only, and import never changes them. The AI providers you set up (with their keys) are not in the file either, so add them again on a new site.', 'presshub-ai-editor' ); ?></p>
        <?php if ( 'done' === $state ) : ?>
            <div class="notice notice-success inline"><p><?php echo esc_html( sprintf( /* translators: %d: GET. */ __( 'Import finished: %d settings changed.', 'presshub-ai-editor' ), isset( $_GET['presshub_import_count'] ) ? (int) $_GET['presshub_import_count'] : 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification ?></p></div>
        <?php elseif ( 'expired' === $state ) : ?>
            <div class="notice notice-warning inline"><p><?php echo esc_html__( 'Nothing was imported: the preview had expired. Choose the file again.', 'presshub-ai-editor' ); ?></p></div>
        <?php endif; ?>
        <p>
            <?php if ( class_exists( $T ) ) : ?>
                <a class="button" href="<?php echo esc_attr( $T::export_url() ); ?>" download><?php echo esc_html__( 'Export settings (JSON, no keys)', 'presshub-ai-editor' ); ?></a>
            <?php endif; ?>
            &nbsp;
            <label for="presshub_settings_file" class="screen-reader-text"><?php echo esc_html__( 'Settings export file', 'presshub-ai-editor' ); ?></label>
            <input type="file" id="presshub_settings_file" name="presshub_settings_file" accept="application/json,.json" form="presshub-settings-import-form" class="presshub-no-dirty" />
            <button type="submit" class="button" form="presshub-settings-import-form"><?php echo esc_html__( 'Preview import', 'presshub-ai-editor' ); ?></button>
        </p>
        <?php if ( $pending && isset( $pending['error'] ) ) : ?>
            <div class="notice notice-error inline"><p><?php echo esc_html( (string) $pending['error'] ); ?></p></div>
        <?php elseif ( $pending && isset( $pending['options'] ) && class_exists( $T ) ) : ?>
            <?php $preview = $T::preview( (array) $pending['options'] ); ?>
            <div class="ph-border-1px-solid-c3c4c7 ph-background-fff ph-padding-12px ph-margin-8px-0 presshub-import-preview">
                <p><strong><?php echo esc_html( sprintf( /* translators: 1: preview, 2: preview, 3: preview. */ __( 'Import preview: %1$d settings would change, %2$d are already the same, %3$d are skipped.', 'presshub-ai-editor' ), count( $preview['changes'] ), $preview['unchanged'], count( $preview['skipped'] ) ) ); ?></strong></p>
                <?php if ( $preview['changes'] ) : ?>
                    <table class="ph-max-width-100pct widefat striped">
                        <thead><tr><th><?php echo esc_html__( 'Setting', 'presshub-ai-editor' ); ?></th><th><?php echo esc_html__( 'Now', 'presshub-ai-editor' ); ?></th><th><?php echo esc_html__( 'After import', 'presshub-ai-editor' ); ?></th></tr></thead>
                        <tbody>
                        <?php foreach ( $preview['changes'] as $key => $change ) : ?>
                            <?php $entry = PressHub_Settings_Registry::get( $key ); ?>
                            <tr>
                                <td><?php echo esc_html( PressHub_Settings_Registry::translated( (string) ( $entry['label'] ?? $key ) ) ); ?><br /><code><?php echo esc_html( $key ); ?></code></td>
                                <td><code><?php echo esc_html( $T::display_value( $change['from'] ) ); ?></code></td>
                                <td><code><?php echo esc_html( $T::display_value( $change['to'] ) ); ?></code></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
                <?php if ( $preview['skipped'] ) : ?>
                    <p class="description"><?php echo esc_html( __( 'Skipped:', 'presshub-ai-editor' ) . ' ' . implode( ', ', array_map( static function ( $k, $why ) { return $k . ' (' . $why . ')'; }, array_keys( $preview['skipped'] ), $preview['skipped'] ) ) ); ?></p>
                <?php endif; ?>
                <p>
                    <button type="submit" class="button button-primary" form="presshub-settings-apply-form" <?php echo $preview['changes'] ? '' : 'disabled="disabled"'; ?>><?php echo esc_html__( 'Apply import', 'presshub-ai-editor' ); ?></button>
                    <span class="description"><?php echo esc_html__( 'Export your current settings first if you may want them back.', 'presshub-ai-editor' ); ?></span>
                </p>
            </div>
        <?php endif; ?>

        <h3 id="presshub-scheduled-for-removal"><?php echo esc_html__( 'Scheduled for removal', 'presshub-ai-editor' ); ?></h3>
        <p class="description"><?php echo esc_html__( 'PressHub no longer reads these settings, so they are no longer shown on their pages. Their saved values are kept until you approve their removal in the clean-up release.', 'presshub-ai-editor' ); ?></p>
        <?php if ( ! $unused ) : ?>
            <p><?php echo esc_html__( 'None.', 'presshub-ai-editor' ); ?></p>
        <?php else : ?>
            <table class="ph-max-width-100pct widefat striped presshub-removal-list">
                <thead><tr>
                    <th><?php echo esc_html__( 'Setting', 'presshub-ai-editor' ); ?></th>
                    <th><?php echo esc_html__( 'Was shown on', 'presshub-ai-editor' ); ?></th>
                    <th><?php echo esc_html__( 'Saved value', 'presshub-ai-editor' ); ?></th>
                    <th><?php echo esc_html__( 'Why it is unused', 'presshub-ai-editor' ); ?></th>
                    <th><?php echo esc_html__( 'Last read', 'presshub-ai-editor' ); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ( $unused as $key => $e ) : ?>
                    <?php $stored = get_option( $key, null ); ?>
                    <tr>
                        <td><?php echo esc_html( PressHub_Settings_Registry::translated( (string) ( $e['label'] ?? $key ) ) ); ?><br /><code><?php echo esc_html( $key ); ?></code></td>
                        <td><?php echo esc_html( (string) ( $e['was_shown_on'] ?? '' ) ); ?></td>
                        <td><code><?php echo esc_html( class_exists( $T ) ? $T::display_value( $stored, ! empty( $e['secret'] ) ) : '' ); ?></code></td>
                        <td><?php echo esc_html( (string) ( $e['unused_reason'] ?? '' ) ); ?></td>
                        <td><?php echo esc_html( (string) ( $e['last_read'] ?? '' ) ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        <?php
    }

    /** A 0/1 switch whose default is on (#233). */
    public function render_switch_field( string $option, string $label, string $help = '' ) {
        $on = PressHub_AI_Settings_Storage::get_switch( $option );
        ?>
        <label for="<?php echo esc_attr( $option ); ?>">
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="1" <?php checked( true, $on ); ?> />
            <?php echo esc_html( $label ); ?>
        </label>
        <?php if ( '' !== $help ) : ?>
            <p class="description"><?php echo esc_html( $help ); ?></p>
        <?php endif; ?>
        <?php
    }

    /**
     * Editorial knowledge tab (#233): switches for the context PressHub adds to
     * every AI call, which used to exist only as code filters.
     */
    // ------------------------------------------------------------------
    // Phase 2 layout helpers (#234).
    // ------------------------------------------------------------------

    /** The Daily Briefing groups, in page order: anchor id => label. */
    public static function briefing_groups(): array {
        return [
            'briefing-schedule'   => __( 'Schedule', 'presshub-ai-editor' ),
            'briefing-sources'    => __( 'Sources & harvesting', 'presshub-ai-editor' ),
            'briefing-text'       => __( 'Text story', 'presshub-ai-editor' ),
            'briefing-podcast'    => __( 'Podcast script', 'presshub-ai-editor' ),
            'briefing-voices'     => __( 'Voices & audio', 'presshub-ai-editor' ),
            'briefing-publishing' => __( 'Publishing', 'presshub-ai-editor' ),
            'briefing-research'   => __( 'Research articles', 'presshub-ai-editor' ),
        ];
    }

    /** Enabled social accounts in the sources list (types the monitor reads). */
    public static function monitored_accounts(): array {
        $types    = class_exists( 'PressHub_AI_Social_Monitor' ) ? PressHub_AI_Social_Monitor::SOURCE_TYPES : [ 'social_x' => 'x', 'social_tiktok' => 'tiktok', 'social_facebook' => 'facebook' ];
        $accounts = [];
        foreach ( PressHub_AI_Settings_Storage::get_briefing_sources() as $src ) {
            if ( isset( $types[ (string) ( $src['type'] ?? '' ) ] ) ) {
                $accounts[] = $src;
            }
        }
        return $accounts;
    }

    /**
     * Sources & harvesting row that points to Social listening, so the
     * monitor switch has one home (#234).
     */
    public function render_social_sources_summary_row() {
        $enabled  = PressHub_AI_Settings_Storage::get_social_monitor_enabled();
        $accounts = self::monitored_accounts();
        $active   = count( array_filter( $accounts, static function ( $s ) { return ! empty( $s['enabled'] ); } ) );
        ?>
        <tr>
            <th scope="row"><?php echo esc_html__( 'Social posts as sources', 'presshub-ai-editor' ); ?></th>
            <td>
                <p class="presshub-status-line">
                    <strong><?php echo $enabled ? esc_html__( 'On', 'presshub-ai-editor' ) : esc_html__( 'Off', 'presshub-ai-editor' ); ?></strong>
                    &mdash;
                    <?php
                    /* translators: 1: enabled accounts, 2: all social accounts */
                    echo esc_html( sprintf( __( '%1$d of %2$d social accounts enabled.', 'presshub-ai-editor' ), $active, count( $accounts ) ) );
                    ?>
                    <a href="<?php echo esc_url( PressHub_Settings_Sections::url( 'social-listening' ) ); ?>"><?php echo esc_html__( 'Configure in Social listening', 'presshub-ai-editor' ); ?></a>
                </p>
                <p class="description"><?php echo esc_html__( 'Social accounts are added in the source list above with the X, TikTok or Facebook type.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <?php
    }

    /** Read-only list of monitored accounts at the top of Social listening. */
    public function render_monitored_accounts_list() {
        $accounts = self::monitored_accounts();
        ?>
        <h3 id="social-listening-monitoring-title" class="presshub-settings-group-title"><?php echo esc_html__( 'Account monitoring', 'presshub-ai-editor' ); ?></h3>
        <h4><?php echo esc_html__( 'Monitored accounts', 'presshub-ai-editor' ); ?></h4>
        <?php if ( empty( $accounts ) ) : ?>
            <p class="description"><?php echo esc_html__( 'No social accounts yet.', 'presshub-ai-editor' ); ?></p>
        <?php else : ?>
            <table class="ph-max-width-900px widefat striped presshub-monitored-accounts">
                <thead>
                    <tr>
                        <th scope="col"><?php echo esc_html__( 'Account', 'presshub-ai-editor' ); ?></th>
                        <th scope="col"><?php echo esc_html__( 'Platform', 'presshub-ai-editor' ); ?></th>
                        <th scope="col"><?php echo esc_html__( 'Priority', 'presshub-ai-editor' ); ?></th>
                        <th scope="col"><?php echo esc_html__( 'Alignment', 'presshub-ai-editor' ); ?></th>
                        <th scope="col"><?php echo esc_html__( 'Status', 'presshub-ai-editor' ); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( $accounts as $src ) : ?>
                        <tr>
                            <td><a href="<?php echo esc_url( (string) ( $src['url'] ?? '' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( (string) ( $src['name'] ?? $src['url'] ?? '' ) ); ?></a></td>
                            <td><?php echo esc_html( ucfirst( str_replace( 'social_', '', (string) ( $src['type'] ?? '' ) ) ) ); ?></td>
                            <td><?php echo esc_html( (string) ( $src['priority'] ?? '' ) ); ?></td>
                            <td><?php echo esc_html( '' !== (string) ( $src['alignment'] ?? '' ) ? (string) $src['alignment'] : '—' ); ?></td>
                            <td><?php echo ! empty( $src['enabled'] ) ? esc_html__( 'Enabled', 'presshub-ai-editor' ) : esc_html__( 'Disabled', 'presshub-ai-editor' ); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        <p>
            <a href="<?php echo esc_url( PressHub_Settings_Sections::url( 'daily-briefing', 'briefing-sources' ) ); ?>" class="button button-secondary"><?php echo esc_html__( 'Add or edit accounts in Sources & harvesting', 'presshub-ai-editor' ); ?></a>
        </p>
        <?php
    }

    /**
     * Editorial memory settings, shown on the Editorial knowledge tab
     * (#234; they used to be section 4 of Daily Briefing).
     */
    public function render_editorial_memory_section() {
        $links = [];
        if ( class_exists( 'PressHub_AI_Fiches_Admin' ) ) {
            $links[] = [ PressHub_AI_Fiches_Admin::agenda_url(), __( 'Editorial agenda', 'presshub-ai-editor' ) ];
            $links[] = [ admin_url( 'admin.php?page=' . PressHub_AI_Fiches_Admin::POLICY_SLUG ), __( 'Policies', 'presshub-ai-editor' ) ];
            $links[] = [ PressHub_AI_Fiches_Admin::people_url(), __( 'People', 'presshub-ai-editor' ) ];
        }
        ?>
        <table class="form-table" role="presentation">
            <tbody>
                <tr>
                    <th scope="row"><label for="presshub_ai_memory_enabled"><?php echo esc_html__( 'Enable Editorial Memory', 'presshub-ai-editor' ); ?></label></th>
                    <td>
                        <?php $this->render_memory_enabled_field(); ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="presshub_ai_memory_daily_days"><?php echo esc_html__( 'Recent Memory Window (days)', 'presshub-ai-editor' ); ?></label></th>
                    <td>
                        <?php $this->render_memory_daily_days_field(); ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="presshub_ai_memory_background_days"><?php echo esc_html__( 'Background Memory Window (days)', 'presshub-ai-editor' ); ?></label></th>
                    <td>
                        <?php $this->render_memory_background_days_field(); ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="presshub_ai_memory_briefing_budget_chars"><?php echo esc_html__( 'Briefing Memory Budget (chars)', 'presshub-ai-editor' ); ?></label></th>
                    <td>
                        <?php $this->render_memory_briefing_budget_chars_field(); ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="presshub_ai_memory_podcast_budget_chars"><?php echo esc_html__( 'Podcast Memory Budget (chars)', 'presshub-ai-editor' ); ?></label></th>
                    <td>
                        <?php $this->render_memory_podcast_budget_chars_field(); ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php echo esc_html__( 'Memory Retention Window (days)', 'presshub-ai-editor' ); ?></th>
                    <td>
                        <p class="description"><?php
                        echo esc_html( sprintf(
                            /* translators: %d: days */
                            __( 'Kept for %d days. Every retention period is set in one table under Site & system.', 'presshub-ai-editor' ),
                            (int) PressHub_AI_Settings_Storage::get_memory_retention_days()
                        ) );
                        ?> <a href="<?php echo esc_attr( PressHub_Settings_Sections::url( 'site-system', 'logging-retention' ) ); ?>"><?php echo esc_html__( 'Change in Logging & retention', 'presshub-ai-editor' ); ?></a></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php echo esc_html__( 'Model', 'presshub-ai-editor' ); ?></th>
                    <td><?php echo $this->model_line( 'briefing_memory' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in feature_line(). ?></td>
                </tr>
            </tbody>
        </table>
        <?php if ( $links ) : ?>
            <p>
                <?php echo esc_html__( 'Related pages:', 'presshub-ai-editor' ); ?>
                <?php foreach ( $links as $i => $link ) : ?>
                    <?php echo $i ? ' · ' : ''; ?><a href="<?php echo esc_url( $link[0] ); ?>"><?php echo esc_html( $link[1] ); ?></a>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>
        <?php
    }

    public function render_knowledge_tab() {
        $S            = 'PressHub_AI_Settings_Storage';
        $memory_on    = $S::get_memory_enabled();
        $budget_names = [
            'presshub_ai_policy_fiches_budgets'    => __( 'Policy fiches', 'presshub-ai-editor' ),
            'presshub_ai_stakeholders_budgets'     => __( 'People fiches', 'presshub-ai-editor' ),
            'presshub_ai_editorial_agenda_budgets' => __( 'Editorial agenda', 'presshub-ai-editor' ),
            'presshub_ai_fact_checks_budgets'      => __( 'Fact checks', 'presshub-ai-editor' ),
            'presshub_ai_corrections_budgets'      => __( 'Corrections', 'presshub-ai-editor' ),
        ];
        $task_names = [
            'briefing_curation'     => __( 'Briefing curation', 'presshub-ai-editor' ),
            'daily_dossier'         => __( 'Daily dossier', 'presshub-ai-editor' ),
            'podcast_script'        => __( 'Podcast script', 'presshub-ai-editor' ),
            'coauthor_draft'        => __( 'Co-Author draft', 'presshub-ai-editor' ),
            'copilot_chat'          => __( 'Copilot chat', 'presshub-ai-editor' ),
            'coauthor_scorecard'    => __( 'QA scorecard', 'presshub-ai-editor' ),
            'social_tiktok_shorts'  => __( 'Shorts script (TikTok/YouTube)', 'presshub-ai-editor' ),
            'social_short_translation' => __( 'Shorts translation (other languages)', 'presshub-ai-editor' ),
            'generate_image_prompt' => __( 'Image prompt', 'presshub-ai-editor' ),
            'social_copy_'          => __( 'Social copy', 'presshub-ai-editor' ),
            'social_trending_summary' => __( 'Trending summary', 'presshub-ai-editor' ),
            'seo_'                  => __( 'SEO', 'presshub-ai-editor' ),
            'journalist_editor'           => __( 'Journalist editor', 'presshub-ai-editor' ),
            'journalist_researcher'       => __( 'Journalist researcher', 'presshub-ai-editor' ),
            'journalist_investigator'     => __( 'Journalist investigator', 'presshub-ai-editor' ),
            'journalist_writer'           => __( 'Journalist writer', 'presshub-ai-editor' ),
            'journalist_fact_checker'     => __( 'Journalist fact-checker', 'presshub-ai-editor' ),
            'journalist_copy_editor'      => __( 'Journalist copy editor', 'presshub-ai-editor' ),
            'journalist_legal_reviewer'   => __( 'Journalist legal reviewer', 'presshub-ai-editor' ),
            'journalist_seo_editor'       => __( 'Journalist SEO editor', 'presshub-ai-editor' ),
            'research_article'            => __( 'Research article', 'presshub-ai-editor' ),
            'research_topic_selection'    => __( 'Research topic selection', 'presshub-ai-editor' ),
            'research_orchestrator'       => __( 'Research orchestrator', 'presshub-ai-editor' ),
        ];
        ?>
        <?php if ( ! $memory_on ) : ?>
            <div class="notice notice-warning inline"><p><?php echo esc_html__( 'Editorial memory is off (see Editorial memory below), so policy and people fiches are not added whatever the switches below say.', 'presshub-ai-editor' ); ?></p></div>
        <?php endif; ?>
        <table class="form-table" role="presentation">
            <tbody>
                <tr>
                    <th scope="row"><label for="presshub_ai_policy_fiches_enabled"><?php echo esc_html__( 'Policy fiches in AI calls', 'presshub-ai-editor' ); ?></label></th>
                    <td><?php $this->render_switch_field( 'presshub_ai_policy_fiches_enabled', __( 'Add the matching policy fiches', 'presshub-ai-editor' ), __( 'Drafts, briefings, the podcast and social copy get the fiches of the policies a story touches, so the AI keeps every side in view. Default: on.', 'presshub-ai-editor' ) ); ?></td>
                </tr>
                <tr>
                    <th scope="row"><label for="presshub_ai_stakeholders_enabled"><?php echo esc_html__( 'People fiches in AI calls', 'presshub-ai-editor' ); ?></label></th>
                    <td><?php $this->render_switch_field( 'presshub_ai_stakeholders_enabled', __( 'Add the fiches of the people named in a story', 'presshub-ai-editor' ), __( 'Briefings and the podcast use their current role and positions. Default: on.', 'presshub-ai-editor' ) ); ?></td>
                </tr>
                <tr>
                    <th scope="row"><label for="presshub_ai_claim_check_enabled"><?php echo esc_html__( 'Claim checks in curation', 'presshub-ai-editor' ); ?></label></th>
                    <td><?php $this->render_switch_field( 'presshub_ai_claim_check_enabled', __( 'Ask the curator to check claims', 'presshub-ai-editor' ), __( 'Disputed claims are attributed and one-sided coverage is flagged in the briefing. Default: on.', 'presshub-ai-editor' ) ); ?></td>
                </tr>
                <tr>
                    <th scope="row"><label for="presshub_ai_fact_checks_enabled"><?php echo esc_html__( 'Fact checks in AI calls', 'presshub-ai-editor' ); ?></label></th>
                    <td>
                        <?php $this->render_switch_field( 'presshub_ai_fact_checks_enabled', __( 'Note claims a fact-checker found false', 'presshub-ai-editor' ), __( 'When a briefing reports a fact check (for example FactCheck Cyprus finding a photo was altered), it is kept in the editorial memory. Briefings, the podcast, drafts, social posts, Shorts and the Trending roundup that repeat it then say so instead of passing it on as true. Default: on.', 'presshub-ai-editor' ) ); ?>
                        <p><label for="presshub_ai_fact_check_days"><?php echo esc_html__( 'Fact checks kept for (days)', 'presshub-ai-editor' ); ?></label>
                            <input type="number" min="1" max="180" name="presshub_ai_fact_check_days" id="presshub_ai_fact_check_days" value="<?php echo esc_attr( (string) $S::get_fact_check_days() ); ?>" class="small-text" />
                            <span class="description"><?php echo esc_html__( '1 to 180 days. Default: 30.', 'presshub-ai-editor' ); ?></span></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="presshub_ai_pool_cleanup_enabled"><?php echo esc_html__( 'Clean the article pool', 'presshub-ai-editor' ); ?></label></th>
                    <td>
                        <?php $this->render_switch_field( 'presshub_ai_pool_cleanup_enabled', __( 'Drop old and duplicate articles before curation', 'presshub-ai-editor' ), __( 'The curator reads fewer, fresher articles. Default: on.', 'presshub-ai-editor' ) ); ?>
                        <p><label for="presshub_ai_pool_max_age_hours"><?php echo esc_html__( 'Oldest article kept (h)', 'presshub-ai-editor' ); ?></label>
                            <input type="number" min="1" max="720" name="presshub_ai_pool_max_age_hours" id="presshub_ai_pool_max_age_hours" value="<?php echo esc_attr( (string) $S::get_pool_max_age_hours() ); ?>" class="small-text" />
                            <span class="description"><?php echo esc_html__( '1 to 720 hours. Default: 48.', 'presshub-ai-editor' ); ?></span></p>
                    </td>
                </tr>
            </tbody>
        </table>
        <details class="presshub-knowledge-advanced">
            <summary><strong><?php echo esc_html__( 'Advanced: context budgets and duplicate detection', 'presshub-ai-editor' ); ?></strong></summary>
            <table class="form-table" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row"><label for="presshub_ai_pool_duplicate_similarity"><?php echo esc_html__( 'Duplicate similarity (0.1–1)', 'presshub-ai-editor' ); ?></label></th>
                        <td>
                            <input type="number" min="0.1" max="1" step="0.05" name="presshub_ai_pool_duplicate_similarity" id="presshub_ai_pool_duplicate_similarity" value="<?php echo esc_attr( (string) $S::get_pool_duplicate_similarity() ); ?>" class="small-text" />
                            <p class="description"><?php echo esc_html__( 'How alike two articles must be to count as the same story. Lower drops more articles. Default: 0.6.', 'presshub-ai-editor' ); ?></p>
                        </td>
                    </tr>
                    <?php foreach ( $S::context_budget_options() as $option => $defaults ) : ?>
                        <?php $current = $S::get_context_budgets( $option, $defaults ); ?>
                        <tr>
                            <th scope="row"><?php echo esc_html( sprintf( /* translators: %s: option. */ __( '%s context per AI task (characters)', 'presshub-ai-editor' ), $budget_names[ $option ] ?? $option ) ); ?></th>
                            <td>
                                <?php foreach ( $defaults as $task => $default ) : ?>
                                    <?php $field_id = $option . '_' . trim( $task, '_' ); ?>
                                    <label for="<?php echo esc_attr( $field_id ); ?>" class="ph-display-inline-block ph-min-width-12em ph-margin-0-12px-6px-0">
                                        <?php echo esc_html( $task_names[ $task ] ?? $task ); ?>
                                        <input type="number" min="0" max="20000" step="1" name="<?php echo esc_attr( $option . '[' . $task . ']' ); ?>" id="<?php echo esc_attr( $field_id ); ?>" value="<?php echo esc_attr( (string) ( $current[ $task ] ?? $default ) ); ?>" class="ph-width-6em small-text" />
                                    </label>
                                <?php endforeach; ?>
                                <p class="description"><?php echo esc_html( sprintf( /* translators: %s: option. */ __( 'Most characters of %s added to each kind of AI call. 0 leaves that task without them.', 'presshub-ai-editor' ), strtolower( $budget_names[ $option ] ?? $option ) ) ); ?></p>
                                <?php if ( 'presshub_ai_policy_fiches_budgets' === $option && class_exists( 'PressHub_AI_Policy_Fiches' ) ) : ?>
                                    <?php echo self::policy_fit_html( PressHub_AI_Policy_Fiches::fit_report(), $task_names ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in policy_fit_html(). ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </details>
        <p class="description"><?php echo esc_html__( 'Developers can still adjust each of these with its code filter, which runs on top of the value saved here.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /**
     * "Do the published fiches fit?" under the policy fiche budgets: per task,
     * how many published fiches fit on their own with the saved budget, and
     * which do not (they would be left out of that task's calls).
     */
    public static function policy_fit_html( array $report, array $task_names ): string {
        $total = 0;
        foreach ( $report as $row ) {
            $total = max( $total, (int) $row['total'] );
        }
        if ( 0 === $total ) {
            return '<p class="description">' . esc_html__( 'No published policy fiches yet, so nothing to check against these limits.', 'presshub-ai-editor' ) . '</p>';
        }
        $items = '';
        foreach ( $report as $task => $row ) {
            $label = (string) ( $task_names[ $task ] ?? $task );
            if ( (int) $row['budget'] <= 0 ) {
                /* translators: %s: task name */
                $line = sprintf( __( '%s: off (limit 0)', 'presshub-ai-editor' ), $label );
            } else {
                $empty    = (array) ( $row['empty'] ?? [] );
                $too_long = (array) $row['too_long'];
                $sendable = (int) $row['total'] - count( $empty );
                if ( 0 === $sendable ) {
                    /* translators: %s: task name */
                    $line = sprintf( __( '%s: no published fiche has text for this task', 'presshub-ai-editor' ), $label );
                } elseif ( empty( $too_long ) && empty( $empty ) ) {
                    /* translators: 1: task name, 2: number of published fiches */
                    $line = sprintf( __( '%1$s: all %2$d published fiches fit', 'presshub-ai-editor' ), $label, (int) $row['total'] );
                } elseif ( empty( $too_long ) ) {
                    /* translators: 1: task name, 2: number of fiches with text for this task */
                    $line = sprintf( __( '%1$s: all %2$d fiches with text for this task fit', 'presshub-ai-editor' ), $label, $sendable );
                } else {
                    /* translators: 1: task name, 2: fiches that fit, 3: fiches with text for this task, 4: titles that do not fit */
                    $line = sprintf( __( '%1$s: %2$d of %3$d fit; too long: %4$s', 'presshub-ai-editor' ), $label, (int) $row['fit'], $sendable, implode( ', ', $too_long ) );
                }
                if ( ! empty( $empty ) && $sendable > 0 ) {
                    /* translators: %s: fiche titles */
                    $line .= '; ' . sprintf( __( 'nothing to send here: %s', 'presshub-ai-editor' ), implode( ', ', $empty ) );
                }
                if ( ! empty( $row['shortened'] ) ) {
                    /* translators: %s: fiche titles */
                    $line .= '; ' . sprintf( __( 'sent shortened: %s', 'presshub-ai-editor' ), implode( ', ', (array) $row['shortened'] ) );
                }
            }
            $items .= '<li>' . esc_html( $line ) . '</li>';
        }
        return '<p class="description"><strong>' . esc_html__( 'Do the published fiches fit?', 'presshub-ai-editor' ) . '</strong> '
            . esc_html( sprintf(
                /* translators: %d: most fiches sent in one call */
                __( 'Each fiche alone, with the limits saved above. Several fiches in one call share the limit; at most %d are sent.', 'presshub-ai-editor' ),
                class_exists( 'PressHub_AI_Policy_Fiches' ) ? PressHub_AI_Policy_Fiches::MAX_INJECTED : 3
            ) ) . '</p>'
            . '<ul class="presshub-fiche-fit">' . $items . '</ul>';
    }

    public function render_briefing_podcast_preset_field() {
        $option   = 'presshub_ai_briefing_podcast_preset';
        $selected = (string) get_option( $option, '' );
        $presets  = class_exists( 'PressHub_AI_Preset_Store' ) ? PressHub_AI_Preset_Store::get_plugin_defaults() : [];
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>">
            <option value="" <?php echo '' === $selected ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'Standard Conversational (Default)', 'presshub-ai-editor' ); ?></option>
            <?php foreach ( $presets as $preset ) : ?>
                <?php if ( ! empty( $preset['enabled'] ) ) : ?>
                    <option value="<?php echo esc_attr( $preset['slug'] ); ?>" <?php echo $selected === $preset['slug'] ? 'selected="selected"' : ''; ?>>
                        <?php echo esc_html( $preset['name'] ); ?> (<?php echo esc_html( $preset['slug'] ); ?>)
                    </option>
                <?php endif; ?>
            <?php endforeach; ?>
        </select>
        <p class="description"><?php echo esc_html__( 'Instruction preset the podcast scriptwriter follows when it writes the dialogue. Default: Standard Conversational.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_target_duration_field() {
        $option   = 'presshub_ai_briefing_target_duration';
        $selected = (string) get_option( $option, PressHub_AI_Settings_Migration::default_briefing_target_duration() );
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>">
            <option value="3_min" <?php echo '3_min' === $selected ? 'selected="selected"' : ''; ?>><?php echo esc_html__( '3 Minutes (~450 words, 6-8 dialogue turns)', 'presshub-ai-editor' ); ?></option>
            <option value="5_min" <?php echo '5_min' === $selected ? 'selected="selected"' : ''; ?>><?php echo esc_html__( '5 Minutes (~750 words, 12-15 dialogue turns)', 'presshub-ai-editor' ); ?></option>
            <option value="10_min" <?php echo '10_min' === $selected ? 'selected="selected"' : ''; ?>><?php echo esc_html__( '10 Minutes (~1500 words, 20+ dialogue turns)', 'presshub-ai-editor' ); ?></option>
        </select>
        <p class="description"><?php echo esc_html__( 'Target duration and word budget pacing for daily podcast synthesis.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /**
     * Press release inbox rows for Daily Briefing → Sources: the on/off
     * switch, folders and filtering. The mailbox login is in Connections
     * (#247), linked both ways.
     */
    public function render_press_inbox_rows() {
        $enabled    = PressHub_AI_Settings_Storage::get_press_inbox_enabled();
        $folder     = PressHub_AI_Settings_Storage::get_press_inbox_folder();
        $processed  = PressHub_AI_Settings_Storage::get_press_inbox_processed_folder();
        $senders    = implode( "\n", PressHub_AI_Settings_Storage::get_press_inbox_allowed_senders() );
        $max_msgs   = PressHub_AI_Settings_Storage::get_press_inbox_max_messages();
        $max_age    = PressHub_AI_Settings_Storage::get_press_inbox_max_age_hours();
        $max_mb     = PressHub_AI_Settings_Storage::get_press_inbox_max_attachment_mb();
        $extract    = PressHub_AI_Settings_Storage::get_press_inbox_extract_attachments();
        ?>
        <tr class="presshub-press-inbox-heading">
            <th scope="row" colspan="2"><h3 class="ph-margin-1em-0-0"><?php echo esc_html__( 'Press Release Inbox (email)', 'presshub-ai-editor' ); ?></h3>
                <p class="ph-font-weight-normal description"><?php echo esc_html__( 'Before each harvest, emails in this mailbox become press releases in the news pool. Each email is used once and then moved to the processed folder (never deleted). PDF and scanned attachments are read by Gemini; Word files are read directly.', 'presshub-ai-editor' ); ?></p>
            </th>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_press_inbox_enabled"><?php echo esc_html__( 'Read Press Release Inbox', 'presshub-ai-editor' ); ?></label></th>
            <td><label><input type="checkbox" name="presshub_ai_press_inbox_enabled" id="presshub_ai_press_inbox_enabled" value="1" <?php checked( $enabled ); ?> /> <?php echo esc_html__( 'Add emails from this mailbox to every morning and noon harvest', 'presshub-ai-editor' ); ?></label></td>
        </tr>
        <tr>
            <th scope="row"><?php echo esc_html__( 'Mailbox login', 'presshub-ai-editor' ); ?></th>
            <td>
                <?php echo PressHub_Connection_Status::render_pill( 'press_inbox' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                <a href="<?php echo esc_url( PressHub_Settings_Sections::url( 'connections', 'press-inbox' ) ); ?>"><?php echo esc_html__( 'Server, user name and password are in Connections → Press inbox', 'presshub-ai-editor' ); ?></a>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_press_inbox_folder"><?php echo esc_html__( 'Folders', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <label for="presshub_ai_press_inbox_folder"><?php echo esc_html__( 'Read from', 'presshub-ai-editor' ); ?></label>
                <input type="text" name="presshub_ai_press_inbox_folder" id="presshub_ai_press_inbox_folder" value="<?php echo esc_attr( $folder ); ?>" class="ph-width-12em regular-text code" />
                <label for="presshub_ai_press_inbox_processed_folder" class="ph-margin-left-8px"><?php echo esc_html__( 'Move used emails to', 'presshub-ai-editor' ); ?></label>
                <input type="text" name="presshub_ai_press_inbox_processed_folder" id="presshub_ai_press_inbox_processed_folder" value="<?php echo esc_attr( $processed ); ?>" class="ph-width-12em regular-text code" />
                <p class="description"><?php echo esc_html__( 'The processed folder is created if it does not exist. Emails that are skipped (sender not allowed, too old, too large) stay in the inbox, marked as read.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_press_inbox_allowed_senders"><?php echo esc_html__( 'Allowed Senders', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <textarea name="presshub_ai_press_inbox_allowed_senders" id="presshub_ai_press_inbox_allowed_senders" rows="4" class="large-text code" placeholder="pio.gov.cy&#10;police.gov.cy&#10;someone@example.com"><?php echo esc_html( $senders ); ?></textarea>
                <p class="description"><?php echo esc_html__( 'One address or domain per line (a domain also covers its subdomains). Leave empty to accept every sender.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><?php echo esc_html__( 'Inbox Limits', 'presshub-ai-editor' ); ?></th>
            <td>
                <label><?php echo esc_html__( 'Max emails per harvest', 'presshub-ai-editor' ); ?> <input type="number" min="1" max="100" name="presshub_ai_press_inbox_max_messages" id="presshub_ai_press_inbox_max_messages" value="<?php echo esc_attr( (string) $max_msgs ); ?>" class="small-text" /></label>
                &nbsp; <label><?php echo esc_html__( 'Ignore emails older than (hours)', 'presshub-ai-editor' ); ?> <input type="number" min="1" max="720" name="presshub_ai_press_inbox_max_age_hours" id="presshub_ai_press_inbox_max_age_hours" value="<?php echo esc_attr( (string) $max_age ); ?>" class="small-text" /></label>
                <br /><label><?php echo esc_html__( 'Max attachment size (MB)', 'presshub-ai-editor' ); ?> <input type="number" min="1" max="25" name="presshub_ai_press_inbox_max_attachment_mb" id="presshub_ai_press_inbox_max_attachment_mb" value="<?php echo esc_attr( (string) $max_mb ); ?>" class="small-text" /></label>
                <p><label><input type="checkbox" name="presshub_ai_press_inbox_extract_attachments" id="presshub_ai_press_inbox_extract_attachments" value="1" <?php checked( $extract ); ?> /> <?php echo esc_html__( 'Read attachments (PDF and images through Gemini, Word directly)', 'presshub-ai-editor' ); ?></label></p>
            </td>
        </tr>
        <?php
    }

    /**
     * The press inbox login for Connections (#247): server, user name,
     * password, timeout and the connection test.
     */
    public function render_press_inbox_login_rows() {
        $host       = PressHub_AI_Settings_Storage::get_press_inbox_host();
        $port       = PressHub_AI_Settings_Storage::get_press_inbox_port();
        $encryption = PressHub_AI_Settings_Storage::get_press_inbox_encryption();
        $verify     = PressHub_AI_Settings_Storage::get_press_inbox_verify_ssl();
        $username   = PressHub_AI_Settings_Storage::get_press_inbox_username();
        $has_pass   = '' !== PressHub_AI_Settings_Storage::get_press_inbox_password();
        $timeout    = PressHub_AI_Settings_Storage::get_press_inbox_timeout();
        ?>
        <tr>
            <th scope="row"><label for="presshub_ai_press_inbox_host"><?php echo esc_html__( 'Incoming Mail Server (IMAP)', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <input type="text" name="presshub_ai_press_inbox_host" id="presshub_ai_press_inbox_host" value="<?php echo esc_attr( $host ); ?>" class="regular-text code" placeholder="presshub.cy" />
                <label for="presshub_ai_press_inbox_port" class="ph-margin-left-8px"><?php echo esc_html__( 'Port', 'presshub-ai-editor' ); ?></label>
                <input type="number" min="1" max="65535" name="presshub_ai_press_inbox_port" id="presshub_ai_press_inbox_port" value="<?php echo esc_attr( (string) $port ); ?>" class="small-text" />
                <select name="presshub_ai_press_inbox_encryption" id="presshub_ai_press_inbox_encryption">
                    <option value="ssl" <?php selected( $encryption, 'ssl' ); ?>><?php echo esc_html__( 'SSL/TLS (port 993)', 'presshub-ai-editor' ); ?></option>
                    <option value="tls" <?php selected( $encryption, 'tls' ); ?>><?php echo esc_html__( 'STARTTLS (port 143)', 'presshub-ai-editor' ); ?></option>
                    <option value="none" <?php selected( $encryption, 'none' ); ?>><?php echo esc_html__( 'None (not recommended)', 'presshub-ai-editor' ); ?></option>
                </select>
                <p><label><input type="checkbox" name="presshub_ai_press_inbox_verify_ssl" id="presshub_ai_press_inbox_verify_ssl" value="1" <?php checked( $verify ); ?> /> <?php echo esc_html__( 'Verify the server certificate (turn off only if the mail server uses a self-signed certificate)', 'presshub-ai-editor' ); ?></label></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_press_inbox_username"><?php echo esc_html__( 'Mailbox Username', 'presshub-ai-editor' ); ?></label></th>
            <td><input type="text" name="presshub_ai_press_inbox_username" id="presshub_ai_press_inbox_username" value="<?php echo esc_attr( $username ); ?>" class="regular-text" autocomplete="off" placeholder="press@presshub.cy" />
                <?php self::registry_help( 'presshub_ai_press_inbox_username' ); ?>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_press_inbox_password"><?php echo esc_html__( 'Mailbox Password', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <?php
                PressHub_Secret_Field::render( [
                    'name'         => 'presshub_ai_press_inbox_password',
                    'masked'       => $has_pass ? '••••••••' : '',
                    'remove_name'  => 'presshub_ai_remove_press_inbox_password',
                    'remove_label' => __( 'Remove the saved password', 'presshub-ai-editor' ),
                    'placeholder'  => __( 'Type the new password', 'presshub-ai-editor' ),
                    'replace_label' => __( 'Replace password', 'presshub-ai-editor' ),
                    'add_label'     => __( 'Add password', 'presshub-ai-editor' ),
                ] );
                ?>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_press_inbox_timeout"><?php echo esc_html__( 'Connection timeout', 'presshub-ai-editor' ); ?></label></th>
            <td><input type="number" min="5" max="120" name="presshub_ai_press_inbox_timeout" id="presshub_ai_press_inbox_timeout" value="<?php echo esc_attr( (string) $timeout ); ?>" class="small-text" /> <?php echo esc_html__( 'seconds', 'presshub-ai-editor' ); ?></td>
        </tr>
        <tr>
            <th scope="row"><?php echo esc_html__( 'Status', 'presshub-ai-editor' ); ?></th>
            <td>
                <?php echo PressHub_Connection_Status::render_pill( 'press_inbox' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                <button type="button" class="button" id="presshub-ai-test-press-inbox"><?php echo esc_html__( 'Test connection', 'presshub-ai-editor' ); ?></button>
                <span class="ph-float-none spinner" id="presshub-ai-test-press-inbox-spinner"></span>
                <span id="presshub-ai-test-press-inbox-result" role="status" aria-live="polite"></span>
                <p class="description"><?php echo esc_html__( 'Uses the saved settings for incoming (IMAP) and outgoing (SMTP): save first if you changed anything. Nothing is moved or marked during the test.', 'presshub-ai-editor' ); ?></p>
                <p><a href="<?php echo esc_url( PressHub_Settings_Sections::url( 'daily-briefing', 'briefing-sources' ) ); ?>"><?php echo esc_html__( 'Folders, allowed senders and limits are in Daily Briefing → Sources & harvesting', 'presshub-ai-editor' ); ?></a></p>
            </td>
        </tr>
        <?php
    }

    /**
     * Social media monitoring (X / TikTok) rows for the Daily Briefing tab.
     */
    public function render_social_monitor_rows() {
        $S          = 'PressHub_AI_Settings_Storage';
        $enabled    = $S::get_social_monitor_enabled();
        $interval   = $S::get_social_monitor_interval_min();
        $max_age    = $S::get_social_monitor_max_age_hours();
        $per_acct   = $S::get_social_monitor_max_posts_per_account();
        $per_run    = $S::get_social_monitor_max_posts_per_harvest();
        $list_url   = $S::get_social_monitor_x_list_url();
        $transcribe = $S::get_social_monitor_transcribe_videos();
        $max_secs   = $S::get_social_monitor_max_video_seconds();
        $max_mb     = $S::get_social_monitor_max_video_mb();

        $targets  = class_exists( 'PressHub_AI_Social_Monitor' ) ? PressHub_AI_Social_Monitor::get_targets() : [];
        $store    = class_exists( 'PressHub_AI_Social_Monitor' ) ? PressHub_AI_Social_Monitor::load() : [];
        $waiting  = 0;
        foreach ( $store as $p ) {
            if ( '' === (string) ( $p['used_in'] ?? '' ) ) {
                $waiting++;
            }
        }
        $last_scan = (int) get_option( 'presshub_ai_social_monitor_last_scan', 0 );
        $last_txt  = $last_scan > 0
            ? ( function_exists( 'wp_date' ) ? wp_date( 'j/n/Y H:i', $last_scan ) : gmdate( 'j/n/Y H:i', $last_scan ) )
            : __( 'never', 'presshub-ai-editor' );
        ?>
        <tr class="presshub-social-monitor-heading">
            <th scope="row" colspan="2"><h3 class="ph-margin-1em-0-0"><?php echo esc_html__( 'Social Media Monitoring (X, TikTok and Facebook)', 'presshub-ai-editor' ); ?></h3>
                <p class="ph-font-weight-normal description"><?php echo esc_html__( 'Add accounts as News Sources of type "X (Twitter) Account", "TikTok Account" or "Facebook Page". The social worker (Pull Mode) reads them with its browser and sends new posts here; X and TikTok videos are transcribed by Gemini, Facebook posts are read as text. Each post is used in one edition. Facebook Pages need a Facebook reader session on the worker (npm run login -- facebook --reader).', 'presshub-ai-editor' ); ?></p>
                <p class="ph-font-weight-normal description"><?php echo esc_html( sprintf(
                    /* translators: 1: number of accounts, 2: posts waiting, 3: last scan time */
                    __( 'Monitored accounts: %1$d. Posts waiting for the next harvest: %2$d. Last scan handed to the worker: %3$s.', 'presshub-ai-editor' ),
                    count( $targets ),
                    $waiting,
                    $last_txt
                ) ); ?></p>
            </th>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_social_monitor_enabled"><?php echo esc_html__( 'Monitor Social Accounts', 'presshub-ai-editor' ); ?></label></th>
            <td><label><input type="checkbox" name="presshub_ai_social_monitor_enabled" id="presshub_ai_social_monitor_enabled" value="1" <?php checked( $enabled ); ?> /> <?php echo esc_html__( 'Let the worker scan the X and TikTok sources and add their posts to the harvest', 'presshub-ai-editor' ); ?></label></td>
        </tr>
        <tr>
            <th scope="row"><?php echo esc_html__( 'Scan Schedule', 'presshub-ai-editor' ); ?></th>
            <td>
                <label><?php echo esc_html__( 'Scan every (minutes)', 'presshub-ai-editor' ); ?> <input type="number" min="30" max="1440" name="presshub_ai_social_monitor_interval_min" id="presshub_ai_social_monitor_interval_min" value="<?php echo esc_attr( (string) $interval ); ?>" class="small-text" /></label>
                &nbsp; <label><?php echo esc_html__( 'Ignore posts older than (hours)', 'presshub-ai-editor' ); ?> <input type="number" min="1" max="168" name="presshub_ai_social_monitor_max_age_hours" id="presshub_ai_social_monitor_max_age_hours" value="<?php echo esc_attr( (string) $max_age ); ?>" class="small-text" /></label>
                <p class="description"><?php echo esc_html__( 'An extra scan is also requested in the 30 minutes before each scheduled harvest. Fewer scans mean fewer page visits and less risk for the reader accounts.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><?php echo esc_html__( 'Post Limits', 'presshub-ai-editor' ); ?></th>
            <td>
                <label><?php echo esc_html__( 'Max new posts per account per scan', 'presshub-ai-editor' ); ?> <input type="number" min="1" max="50" name="presshub_ai_social_monitor_max_posts_per_account" id="presshub_ai_social_monitor_max_posts_per_account" value="<?php echo esc_attr( (string) $per_acct ); ?>" class="small-text" /></label>
                &nbsp; <label><?php echo esc_html__( 'Max posts per harvest', 'presshub-ai-editor' ); ?> <input type="number" min="1" max="100" name="presshub_ai_social_monitor_max_posts_per_harvest" id="presshub_ai_social_monitor_max_posts_per_harvest" value="<?php echo esc_attr( (string) $per_run ); ?>" class="small-text" /></label>
                <p class="description"><?php echo esc_html__( 'Newest posts are used first. They are placed before the web articles, so keep this below the "Maximum Articles Sent to Curation LLM" setting.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_social_monitor_x_list_url"><?php echo esc_html__( 'X List (optional)', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <input type="url" name="presshub_ai_social_monitor_x_list_url" id="presshub_ai_social_monitor_x_list_url" value="<?php echo esc_attr( $list_url ); ?>" class="regular-text code" placeholder="https://x.com/i/lists/1234567890" />
                <p class="description"><?php echo esc_html__( 'A private List on the reader account that contains the monitored X accounts. The worker then reads one page instead of one per account. When this is set, profiles are not visited, so every monitored X source must be in the List. Accounts in the List that are not News Sources are ignored.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><?php echo esc_html__( 'Videos', 'presshub-ai-editor' ); ?></th>
            <td>
                <label><input type="checkbox" name="presshub_ai_social_monitor_transcribe_videos" id="presshub_ai_social_monitor_transcribe_videos" value="1" <?php checked( $transcribe ); ?> /> <?php echo esc_html__( 'Transcribe and describe videos with Gemini', 'presshub-ai-editor' ); ?></label>
                <br /><label><?php echo esc_html__( 'Skip videos longer than (seconds)', 'presshub-ai-editor' ); ?> <input type="number" min="10" max="600" name="presshub_ai_social_monitor_max_video_seconds" id="presshub_ai_social_monitor_max_video_seconds" value="<?php echo esc_attr( (string) $max_secs ); ?>" class="small-text" /></label>
                &nbsp; <label><?php echo esc_html__( 'Max video file size (MB)', 'presshub-ai-editor' ); ?> <input type="number" min="1" max="20" name="presshub_ai_social_monitor_max_video_mb" id="presshub_ai_social_monitor_max_video_mb" value="<?php echo esc_attr( (string) $max_mb ); ?>" class="small-text" /></label>
                <p class="description"><?php echo esc_html__( 'Needs a Gemini provider. Gemini accepts inline files up to about 20 MB; the worker picks the smallest X video quality that fits.', 'presshub-ai-editor' ); ?></p>
                <p class="description"><?php echo esc_html__( 'Longer videos: a worker set up with local transcription (whisper.cpp, see the worker README) transcribes them on its own machine and sends only the text. The harvest waits up to an hour for those transcripts.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <?php
    }

    /**
     * Trending in Cyprus: social roundup post settings.
     */
    public function render_social_trending_rows() {
        $S         = 'PressHub_AI_Settings_Storage';
        $enabled   = $S::get_social_trending_enabled();
        $times_val = implode( ', ', $S::get_social_trending_times() );
        $platforms = $S::get_social_trending_platforms();
        $keywords  = implode( "\n", $S::get_social_trending_keywords() );
        $hashtags  = implode( "\n", $S::get_social_trending_hashtags() );
        $fb_pages  = implode( "\n", $S::get_social_trending_facebook_pages() );
        $category  = $S::get_social_trending_category();
        $mode      = $S::get_social_trending_post_mode();
        $status    = $S::get_social_trending_post_status();
        $title     = $S::get_social_trending_title();
        $max_items = $S::get_social_trending_max_items();
        $per_plat  = $S::get_social_trending_max_per_platform();
        $max_age   = $S::get_social_trending_max_age_hours();
        $min_eng   = $S::get_social_trending_min_engagement();
        $excluded  = implode( "\n", $S::get_social_trending_excluded_words() );
        $brief_on  = $S::get_social_trending_briefing_enabled();
        $summary_on = $S::get_social_trending_summary_enabled();
        $brief_n   = $S::get_social_trending_briefing_count();
        $per_acct  = $S::get_trending_max_per_account();
        $tz_name   = class_exists( 'PressHub_AI_Social_Trending' ) ? PressHub_AI_Social_Trending::timezone()->getName() : 'UTC';
        $lead_min  = (int) round( ( class_exists( 'PressHub_AI_Social_Trending' ) ? PressHub_AI_Social_Trending::run_lead_sec() : 2400 ) / 60 );
        $next_slots = class_exists( 'PressHub_AI_Social_Trending' ) ? PressHub_AI_Social_Trending::next_slot_labels( time(), 3 ) : [];

        $state    = class_exists( 'PressHub_AI_Social_Trending' ) ? PressHub_AI_Social_Trending::get_state() : [];
        $fmt      = static function ( $ts ) {
            $ts = (int) $ts;
            return $ts > 0 ? ( function_exists( 'wp_date' ) ? wp_date( 'j/n/Y H:i', $ts ) : gmdate( 'j/n/Y H:i', $ts ) ) : __( 'never', 'presshub-ai-editor' );
        };
        $last_post = (int) ( $state['last_post_id'] ?? 0 );
        $run_url   = function_exists( 'wp_nonce_url' ) && class_exists( 'PressHub_AI_Social_Trending' )
            ? wp_nonce_url( admin_url( 'admin-post.php?action=' . PressHub_AI_Social_Trending::RUN_ACTION ), PressHub_AI_Social_Trending::RUN_ACTION )
            : '';
        $labels = [
            'x'         => __( 'X (worker: search, Top tab)', 'presshub-ai-editor' ),
            'tiktok'    => __( 'TikTok (worker: video search)', 'presshub-ai-editor' ),
            'instagram' => __( 'Instagram (Graph API hashtag top posts)', 'presshub-ai-editor' ),
            'facebook'  => __( 'Facebook (worker: the Pages listed below)', 'presshub-ai-editor' ),
        ];
        ?>
        <tr class="presshub-social-trending-heading">
            <th scope="row" colspan="2"><h3 class="ph-margin-1em-0-0"><?php echo esc_html__( 'Trending in Cyprus: Social Roundup Post', 'presshub-ai-editor' ); ?></h3>
                <p class="ph-font-weight-normal description"><?php echo esc_html__( 'At the daily times below, collect the most engaging recent posts about Cyprus and publish them as a roundup post in their own category. X, TikTok and Facebook are read by the social worker (Pull Mode, reader sessions); Instagram uses the Instagram account and Meta token from PressHub › Settings › Connections › Social accounts.', 'presshub-ai-editor' ); ?></p>
                <p class="ph-font-weight-normal description"><?php
                    echo esc_html( sprintf(
                        /* translators: 1: last run, 2: posts in last roundup, 3: run status */
                        __( 'Last run: %1$s. Posts in the last roundup: %2$d. %3$s', 'presshub-ai-editor' ),
                        $fmt( $state['last_run'] ?? 0 ),
                        (int) ( $state['last_count'] ?? 0 ),
                        ! empty( $state['open'] ) ? __( 'A run is waiting for the worker.', 'presshub-ai-editor' ) : ''
                    ) );
                    if ( $last_post > 0 && function_exists( 'get_permalink' ) ) {
                        echo ' <a href="' . esc_url( (string) get_permalink( $last_post ) ) . '" target="_blank">' . esc_html__( 'View the roundup', 'presshub-ai-editor' ) . '</a>';
                    }
                    if ( '' !== (string) ( $state['last_note'] ?? '' ) ) {
                        echo '<br />' . esc_html( (string) $state['last_note'] );
                    }
                ?></p>
            </th>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_social_trending_enabled"><?php echo esc_html__( 'Publish Trending Roundup', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <label><input type="checkbox" name="presshub_ai_social_trending_enabled" id="presshub_ai_social_trending_enabled" value="1" <?php checked( $enabled ); ?> /> <?php echo esc_html__( 'Collect trending Cyprus posts and publish the roundup', 'presshub-ai-editor' ); ?></label>
                <?php if ( $enabled && '' !== $run_url ) : ?>
                    &nbsp; <a class="button" href="<?php echo esc_url( $run_url ); ?>"><?php echo esc_html__( 'Refresh now', 'presshub-ai-editor' ); ?></a>
                <?php endif; ?>
                <p class="description"><?php echo esc_html__( 'Each refresh is a handful of page visits per platform on the reader accounts. "Refresh now" starts a run at once and publishes it at once.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_social_trending_times"><?php echo esc_html__( 'Daily roundup times', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <input type="text" class="regular-text" name="presshub_ai_social_trending_times" id="presshub_ai_social_trending_times" value="<?php echo esc_attr( $times_val ); ?>" />
                <p class="description"><?php
                    echo esc_html( sprintf(
                        /* translators: 1: site time zone name, 2: minutes before a slot */
                        __( 'Comma-separated times when the roundup post should go live each day, in the site time zone (%1$s), for example 08:00, 14:00, 22:00. The run starts about %2$d minutes before each time so the post is ready at its slot; a post finished early is scheduled for its time, and a late one goes out at once. Slots missed by more than 2 hours are skipped. Default: 08:00, 14:00, 22:00.', 'presshub-ai-editor' ),
                        $tz_name,
                        $lead_min
                    ) );
                ?></p>
                <p class="description"><strong><?php echo esc_html__( 'Next roundups:', 'presshub-ai-editor' ); ?></strong> <?php echo esc_html( $next_slots ? implode( ', ', $next_slots ) . ' (' . $tz_name . ')' : __( 'none scheduled', 'presshub-ai-editor' ) ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><?php echo esc_html__( 'Platforms', 'presshub-ai-editor' ); ?></th>
            <td>
                <?php foreach ( $labels as $p => $label ) : ?>
                    <label class="ph-display-block"><input type="checkbox" name="presshub_ai_social_trending_platform_<?php echo esc_attr( $p ); ?>" id="presshub_ai_social_trending_platform_<?php echo esc_attr( $p ); ?>" value="1" <?php checked( in_array( $p, $platforms, true ) ); ?> /> <?php echo esc_html( $label ); ?></label>
                <?php endforeach; ?>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_social_trending_keywords"><?php echo esc_html__( 'Search Terms (X, TikTok)', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <textarea name="presshub_ai_social_trending_keywords" id="presshub_ai_social_trending_keywords" rows="5" class="large-text code"><?php echo esc_textarea( $keywords ); ?></textarea>
                <p class="description"><?php echo esc_html__( 'One per line. X runs two Top searches: the Greek terms (Greek-language posts only, lower like threshold) and the other terms (higher threshold), so global English posts do not crowd out local ones. TikTok also searches the first two terms.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_social_trending_hashtags"><?php echo esc_html__( 'Hashtags (Instagram, TikTok)', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <textarea name="presshub_ai_social_trending_hashtags" id="presshub_ai_social_trending_hashtags" rows="3" class="large-text code"><?php echo esc_textarea( $hashtags ); ?></textarea>
                <p class="description"><?php echo esc_html__( 'Up to 5, without #. The worker opens the TikTok page of the first three (they show newer videos than search). Instagram allows 30 different hashtags per account per week, so change them rarely. The Meta app needs the instagram_basic permission and Instagram Public Content Access.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_social_trending_facebook_pages"><?php echo esc_html__( 'Facebook Pages', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <textarea name="presshub_ai_social_trending_facebook_pages" id="presshub_ai_social_trending_facebook_pages" rows="4" class="large-text code" placeholder="https://www.facebook.com/philenews"><?php echo esc_textarea( $fb_pages ); ?></textarea>
                <p class="description"><?php echo esc_html__( 'One Page URL per line. Facebook has no public search, so the worker reads these Cypriot Pages and the roundup keeps their most engaging recent posts. Each Page is one visit per refresh. Needs a Facebook reader session on the worker.', 'presshub-ai-editor' ); ?>
                    <button type="button" class="button-link" onclick="document.getElementById('presshub_ai_social_trending_facebook_pages').value = <?php echo esc_attr( wp_json_encode( PressHub_AI_Settings_Storage::SOCIAL_TRENDING_DEFAULT_FACEBOOK_PAGES ) ); ?>;"><?php echo esc_html__( 'Load the starter list of Cyprus news Pages', 'presshub-ai-editor' ); ?></button></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_social_trending_excluded_words"><?php echo esc_html__( 'Excluded Words', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <textarea name="presshub_ai_social_trending_excluded_words" id="presshub_ai_social_trending_excluded_words" rows="4" class="large-text code"><?php echo esc_textarea( $excluded ); ?></textarea>
                <p class="description"><?php echo esc_html__( 'One word or phrase per line. Posts that contain one (as a whole word, in the text, name or handle) are left out of the roundup. Useful against crypto, betting and similar spam.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><?php echo esc_html__( 'Selection', 'presshub-ai-editor' ); ?></th>
            <td>
                <label><?php echo esc_html__( 'Posts in the roundup', 'presshub-ai-editor' ); ?> <input type="number" min="3" max="50" name="presshub_ai_social_trending_max_items" id="presshub_ai_social_trending_max_items" value="<?php echo esc_attr( (string) $max_items ); ?>" class="small-text" /></label>
                &nbsp; <label><?php echo esc_html__( 'Max per platform', 'presshub-ai-editor' ); ?> <input type="number" min="1" max="20" name="presshub_ai_social_trending_max_per_platform" id="presshub_ai_social_trending_max_per_platform" value="<?php echo esc_attr( (string) $per_plat ); ?>" class="small-text" /></label>
                <br /><label><?php echo esc_html__( 'Only posts from the last (hours)', 'presshub-ai-editor' ); ?> <input type="number" min="1" max="72" name="presshub_ai_social_trending_max_age_hours" id="presshub_ai_social_trending_max_age_hours" value="<?php echo esc_attr( (string) $max_age ); ?>" class="small-text" /></label>
                &nbsp; <label><?php echo esc_html__( 'Minimum engagement', 'presshub-ai-editor' ); ?> <input type="number" min="0" max="100000" name="presshub_ai_social_trending_min_engagement" id="presshub_ai_social_trending_min_engagement" value="<?php echo esc_attr( (string) $min_eng ); ?>" class="small-text" /></label>
                <br /><label for="presshub_ai_social_trending_max_per_account"><?php echo esc_html__( 'Trending posts per account', 'presshub-ai-editor' ); ?></label> <input type="number" min="1" max="10" name="presshub_ai_social_trending_max_per_account" id="presshub_ai_social_trending_max_per_account" value="<?php echo esc_attr( (string) $per_acct ); ?>" class="small-text" />
                <p class="description"><?php echo esc_html__( 'Engagement is likes + 2 × comments + 3 × shares. Posts are ranked within each platform by engagement and freshness, then the platforms take turns so the roundup stays mixed. "Trending posts per account" caps how many posts one account gets on each platform (default 1), and a story that several posts share (same link or same opening text) is shown once.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_social_trending_summary_enabled"><?php echo esc_html__( 'AI summary', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <label><input type="checkbox" name="presshub_ai_social_trending_summary_enabled" id="presshub_ai_social_trending_summary_enabled" value="1" <?php checked( $summary_on ); ?> /> <?php echo esc_html__( 'Open each roundup with a short AI summary of what the posts are about', 'presshub-ai-editor' ); ?></label>
                <p class="description"><?php echo esc_html__( 'The social AI provider writes a short Greek paragraph on what the posts are about, shown above the posts. It is written again only when the posts in the roundup change. If the AI fails, the roundup is published without it.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_social_trending_briefing_enabled"><?php echo esc_html__( 'Use in the Briefing', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <label><input type="checkbox" name="presshub_ai_social_trending_briefing_enabled" id="presshub_ai_social_trending_briefing_enabled" value="1" <?php checked( $brief_on ); ?> /> <?php echo esc_html__( 'Add the top trending posts to each briefing edition', 'presshub-ai-editor' ); ?></label>
                &nbsp; <label><?php echo esc_html__( 'Posts per edition', 'presshub-ai-editor' ); ?> <input type="number" min="1" max="15" name="presshub_ai_social_trending_briefing_count" id="presshub_ai_social_trending_briefing_count" value="<?php echo esc_attr( (string) $brief_n ); ?>" class="small-text" /></label>
                <p class="description"><?php echo esc_html__( 'The best posts from the roundups since the last edition go into the harvest as one item, "What Cyprus is talking about on social media", marked as public conversation rather than verified news. The brief and the podcast get one short social segment from it. Each post is used once; posts by monitored accounts and by the news sites in the source list are left out, since those already reach the harvest.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><?php echo esc_html__( 'Roundup Post', 'presshub-ai-editor' ); ?></th>
            <td>
                <label><?php echo esc_html__( 'Category', 'presshub-ai-editor' ); ?> <input type="text" name="presshub_ai_social_trending_category" id="presshub_ai_social_trending_category" value="<?php echo esc_attr( $category ); ?>" class="regular-text" /></label>
                <br /><label><?php echo esc_html__( 'Title', 'presshub-ai-editor' ); ?> <input type="text" name="presshub_ai_social_trending_title" id="presshub_ai_social_trending_title" value="<?php echo esc_attr( $title ); ?>" class="regular-text" /></label>
                <br /><label><?php echo esc_html__( 'Each refresh', 'presshub-ai-editor' ); ?>
                    <select name="presshub_ai_social_trending_post_mode" id="presshub_ai_social_trending_post_mode">
                        <option value="daily" <?php selected( $mode, 'daily' ); ?>><?php echo esc_html__( 'updates the day\'s post (new post each day)', 'presshub-ai-editor' ); ?></option>
                        <option value="rolling" <?php selected( $mode, 'rolling' ); ?>><?php echo esc_html__( 'updates one single post', 'presshub-ai-editor' ); ?></option>
                        <option value="each" <?php selected( $mode, 'each' ); ?>><?php echo esc_html__( 'creates a new post', 'presshub-ai-editor' ); ?></option>
                    </select>
                </label>
                &nbsp; <label><?php echo esc_html__( 'New posts are', 'presshub-ai-editor' ); ?>
                    <select name="presshub_ai_social_trending_post_status" id="presshub_ai_social_trending_post_status">
                        <option value="publish" <?php selected( $status, 'publish' ); ?>><?php echo esc_html__( 'published', 'presshub-ai-editor' ); ?></option>
                        <option value="draft" <?php selected( $status, 'draft' ); ?>><?php echo esc_html__( 'saved as drafts', 'presshub-ai-editor' ); ?></option>
                    </select>
                </label>
                <p class="description"><?php echo esc_html__( 'The category is created if it does not exist. In the title, {date} and {time} are replaced with the refresh date and time. X and TikTok posts are embedded; Instagram and Facebook posts are quoted with a link.', 'presshub-ai-editor' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="presshub_ai_social_trending_image_source"><?php echo esc_html__( 'Roundup featured image', 'presshub-ai-editor' ); ?></label></th>
            <td>
                <?php $img_source = PressHub_AI_Settings_Storage::get_social_trending_image_source(); ?>
                <select name="presshub_ai_social_trending_image_source" id="presshub_ai_social_trending_image_source">
                    <option value="top_post" <?php selected( $img_source, 'top_post' ); ?>><?php echo esc_html__( 'The top post\'s picture', 'presshub-ai-editor' ); ?></option>
                    <option value="auto_generate" <?php selected( $img_source, 'auto_generate' ); ?>><?php echo esc_html__( 'An AI image drawn from the roundup', 'presshub-ai-editor' ); ?></option>
                </select>
                <p class="description"><?php echo esc_html__( 'An AI image needs Generate featured images on (Writing & QA → Featured images). It is drawn in the background: the roundup is held as pending, then it and its social posts go out with the AI image, or with the top post\'s picture if drawing fails or takes over 15 minutes. Each roundup post gets its image once. Its template defaults to Editorial cartoon, so a picture drawn from social posts is not taken for a news photo.', 'presshub-ai-editor' ); ?></p>
                <?php echo $this->auto_image_templates_line( [ 'social_trending' ], '', __( 'Prompt template:', 'presshub-ai-editor' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper. ?>
            </td>
        </tr>
        <?php
    }

    /**
     * Issue #80 — Settings-First: granular TTS payload debug toggle.
     * When enabled, every Gemini TTS API call appends a JSON entry to
     * the protected log folder (tts channel) via the
     * `presshub_ai_tts_payload_log` action, so operators can diagnose
     * voice drift and unexpected voice allocation without code changes.
     * Default off so production log size is preserved.
     */
    public function render_log_tts_payloads_field() {
        $option = 'presshub_ai_log_tts_payloads';
        $value  = PressHub_AI_Settings_Storage::get_log_tts_payloads();
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
        <label>
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="1" <?php checked( true, $value ); ?> />
            <?php echo esc_html__( 'Log every Gemini TTS API call (endpoint, masked headers, speaker-voice mapping, prompt text, full JSON request body, response metadata) to the protected log folder (tts channel).', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description">
            <?php echo esc_html__( 'Raw debug dump for developers. Generation records already keep every TTS call (model, voices, request body without audio, status, duration, audio length) for editors, so leave this off unless you need the raw file. Use it only when diagnosing voice drift or unexpected voice allocation during podcast synthesis. Disable in production to keep log file size bounded.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_social_meta_enabled_field() {
        $option = 'presshub_ai_social_meta_enabled';
        $value  = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_social_meta_enabled() : true;
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
        <label>
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="1" <?php checked( true, $value ); ?> />
            <?php echo esc_html__( 'Output OpenGraph, Twitter Card, and meta description tags in wp_head.', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description">
            <?php echo esc_html__( 'Generates og:title, og:description, og:image, og:site_name, twitter:card (summary_large_image), twitter:title, twitter:description, and twitter:image.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_social_meta_all_posts_field() {
        $option = 'presshub_ai_social_meta_all_posts';
        $value  = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_social_meta_all_posts() : true;
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
        <label>
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="1" <?php checked( true, $value ); ?> />
            <?php echo esc_html__( 'Apply to all published single posts (Recommended if you do not use Yoast or RankMath).', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description">
            <?php echo esc_html__( 'When checked, social metadata and title length optimization (<= 60 chars) are output on all single posts. When unchecked, metadata is only emitted for PressHub posts (Daily Briefings, Podcasts, and AI Co-Authored articles).', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_briefing_host_count_field() {
        $option = 'presshub_ai_briefing_host_count';
        $value  = PressHub_AI_Settings_Storage::get_briefing_host_count();
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>">
            <option value="1" <?php echo 1 === $value ? 'selected="selected"' : ''; ?>>
                <?php echo esc_html__( '1 Presenter (Solo Anchor / Monologue)', 'presshub-ai-editor' ); ?>
            </option>
            <option value="2" <?php echo 2 === $value ? 'selected="selected"' : ''; ?>>
                <?php echo esc_html__( '2 Presenters (Co-Hosts Duo - Default)', 'presshub-ai-editor' ); ?>
            </option>
            <option value="3" <?php echo 3 === $value ? 'selected="selected"' : ''; ?>>
                <?php echo esc_html__( '3 Presenters (Roundtable Panel)', 'presshub-ai-editor' ); ?>
            </option>
        </select>
        <p class="description">
            <?php echo esc_html__( 'Select the number of presenters for podcast dialogue synthesis.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_briefing_host_female_field() {
        $option = 'presshub_ai_briefing_host_female';
        $value  = PressHub_AI_Settings_Storage::get_briefing_host_female();
        ?>
        <input type="text" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" />
        <p class="description"><?php echo esc_html__( 'Name of the lead presenter (Presenter 1). Default: Μαρία.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_host_male_field() {
        $option = 'presshub_ai_briefing_host_male';
        $value  = PressHub_AI_Settings_Storage::get_briefing_host_male();
        ?>
        <input type="text" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" />
        <p class="description"><?php echo esc_html__( 'Name of the co-host / commentator (Presenter 2). Default: Νίκος.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_host_tertiary_field() {
        $option = 'presshub_ai_briefing_host_tertiary';
        $value  = PressHub_AI_Settings_Storage::get_briefing_host_tertiary();
        ?>
        <input type="text" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" />
        <p class="description"><?php echo esc_html__( 'Name of the third presenter/commentator (e.g. Κώστας). Default: Presenter 3.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_podcast_languages_field() {
        $option  = 'presshub_ai_briefing_podcast_languages';
        $enabled = PressHub_AI_Settings_Storage::get_briefing_podcast_languages();
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>[]" value="" />
        <fieldset>
            <legend class="screen-reader-text"><?php echo esc_html__( 'Podcast languages', 'presshub-ai-editor' ); ?></legend>
            <?php foreach ( PressHub_AI_Podcast_Translations::LANGUAGES as $lang => $info ) : ?>
                <label>
                    <input type="checkbox" name="<?php echo esc_attr( $option ); ?>[]" id="<?php echo esc_attr( $option . '_' . $lang ); ?>" value="<?php echo esc_attr( $lang ); ?>" <?php checked( in_array( $lang, $enabled, true ) ); ?> />
                    <?php echo esc_html( $info['label'] ); ?>
                </label><br />
            <?php endforeach; ?>
        </fieldset>
        <p class="description"><?php echo esc_html__( 'Also make the podcast in these languages, for YouTube. Needs YouTube Podcast Episodes turned on under Shorts, YouTube. Default: none.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_podcast_language_notes_field( string $lang ) {
        $option = 'presshub_ai_briefing_podcast_language_notes';
        $value  = PressHub_AI_Settings_Storage::get_briefing_podcast_language_notes( $lang );
        $id     = $option . '_' . $lang;
        ?>
        <textarea name="<?php echo esc_attr( $option . '[' . $lang . ']' ); ?>" id="<?php echo esc_attr( $id ); ?>" rows="6" class="large-text" lang="<?php echo esc_attr( $lang ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
        <p class="description"><?php echo esc_html__( 'Place names, institutions and wording the translation must use. They go into every translation of the podcast into this language. Empty the box and save to go back to the built-in notes.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_podcast_language_voices_field( string $lang ) {
        $option      = 'presshub_ai_briefing_podcast_language_voices';
        $current     = PressHub_AI_Settings_Storage::get_briefing_podcast_language_voices( $lang );
        $synthesizer = class_exists( 'PressHub_AI_Audio_Synthesizer' ) ? new PressHub_AI_Audio_Synthesizer() : null;
        $voices      = $synthesizer ? $synthesizer->get_available_voices( 'gemini-2.5' ) : [];
        $female      = $voices['female'] ?? [];
        $male        = $voices['male'] ?? [];
        $host_count  = PressHub_AI_Settings_Storage::get_briefing_host_count();
        $labels      = [
            'presenter_1' => __( 'Presenter 1', 'presshub-ai-editor' ),
            'presenter_2' => __( 'Presenter 2', 'presshub-ai-editor' ),
            'presenter_3' => __( 'Presenter 3', 'presshub-ai-editor' ),
        ];
        ?>
        <fieldset>
            <legend class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: language name */ __( '%s voices', 'presshub-ai-editor' ), PressHub_AI_Podcast_Translations::LANGUAGES[ $lang ]['name'] ) ); ?></legend>
            <?php foreach ( $labels as $presenter => $label ) : ?>
                <?php
                if ( (int) substr( $presenter, -1 ) > max( 1, $host_count ) ) {
                    continue;
                }
                $id       = $option . '_' . $lang . '_' . $presenter;
                $selected = (string) ( $current[ $presenter ] ?? '' );
                ?>
                <label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
                <select name="<?php echo esc_attr( $option . '[' . $lang . '][' . $presenter . ']' ); ?>" id="<?php echo esc_attr( $id ); ?>">
                    <option value="" <?php selected( $selected, '' ); ?>><?php echo esc_html__( 'Same as the Greek podcast', 'presshub-ai-editor' ); ?></option>
                    <?php echo self::unavailable_voice_option( $selected, $female, $male ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped option markup. ?>
                    <?php foreach ( [ __( 'Female Voices', 'presshub-ai-editor' ) => $female, __( 'Male Voices', 'presshub-ai-editor' ) => $male ] as $group_label => $list ) : ?>
                        <?php if ( ! empty( $list ) ) : ?>
                            <optgroup label="<?php echo esc_attr( $group_label ); ?>">
                                <?php foreach ( $list as $key => $v ) : ?>
                                    <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $selected, (string) $key ); ?>><?php echo esc_html( $v['label'] ?? $key ); ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
                <br />
            <?php endforeach; ?>
        </fieldset>
        <p class="description"><?php echo esc_html__( 'Gemini voices speak every language, so the Greek podcast\'s voices are used by default.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_audio_split_by_topic_field() {
        $option = 'presshub_ai_briefing_audio_split_by_topic';
        $checked = PressHub_AI_Settings_Storage::get_briefing_audio_split_by_topic();
        ?>
        <label>
            <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="1" <?php checked( $checked, true ); ?> />
            <?php echo esc_html__( 'Generate audio separately for each topic and stitch seamlessly (Recommended)', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description">
            <?php echo esc_html__( 'Splits the podcast script by topic markers ([TOPIC_START] ... [TOPIC_END]), synthesizes each section with fresh neural context, and stitches them with natural transitions. Prevents voice drift and host persona convergence on longer podcasts.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_briefing_audio_intro_sfx_field() {
        $option = 'presshub_ai_briefing_audio_intro_sfx';
        $value  = PressHub_AI_Settings_Storage::get_briefing_audio_intro_sfx();
        $this->render_sfx_dropdown( $option, $value, __( 'Play at the very beginning of the podcast.', 'presshub-ai-editor' ) );
    }

    public function render_briefing_audio_transition_sfx_field() {
        $option = 'presshub_ai_briefing_audio_transition_sfx';
        $value  = PressHub_AI_Settings_Storage::get_briefing_audio_transition_sfx();
        $this->render_sfx_dropdown( $option, $value, __( 'Inject an audio sound effect (instead of just silence) when transitioning between topics.', 'presshub-ai-editor' ) );
    }

    public function render_briefing_audio_outro_sfx_field() {
        $option = 'presshub_ai_briefing_audio_outro_sfx';
        $value  = PressHub_AI_Settings_Storage::get_briefing_audio_outro_sfx();
        $this->render_sfx_dropdown( $option, $value, __( 'Play at the very end of the podcast.', 'presshub-ai-editor' ) );
    }

    private function render_sfx_dropdown( $option, $value, $desc ) {
        $audio_dir = plugin_dir_path( dirname( __FILE__ ) ) . 'assets/audio/';
        $audio_url = plugin_dir_url( dirname( __FILE__ ) ) . 'assets/audio/';
        $available_sfx = [
            'silence' => __( 'None', 'presshub-ai-editor' )
        ];

        if ( is_dir( $audio_dir ) ) {
            $files = array_merge( (array) glob( $audio_dir . '*.wav' ), (array) glob( $audio_dir . '*.mp3' ) );
            if ( $files ) {
                foreach ( $files as $file ) {
                    $basename = basename( $file );
                    $name_only = pathinfo( $file, PATHINFO_FILENAME );
                    $label    = ucwords( str_replace( [ '-', '_' ], ' ', $name_only ) ) . ' (' . strtoupper( pathinfo( $file, PATHINFO_EXTENSION ) ) . ')';
                    $available_sfx[ $basename ] = $label;
                }
            }
        }
        ?>
        <div class="ph-display-flex ph-align-items-center ph-gap-8px">
            <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" class="regular-text presshub-sfx-select" data-audio-url="<?php echo esc_url( $audio_url ); ?>">
                <?php foreach ( $available_sfx as $sfx_key => $sfx_label ) : ?>
                    <option value="<?php echo esc_attr( $sfx_key ); ?>" <?php selected( $value, $sfx_key ); ?>>
                        <?php echo esc_html( $sfx_label ); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="button" class="button button-secondary presshub-sfx-preview-btn">▶ Preview</button>
        </div>
        <p class="description"><?php echo esc_html( $desc ) . ' ' . esc_html__( 'Note: Custom files must be placed in the plugin assets/audio/ folder.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /**
     * Keeps a stored voice selectable when the speech engine no longer lists
     * it (#256). Without this the browser shows the engine's first voice and
     * the next save stores it although nobody picked it.
     *
     * @param string $selected      Stored voice name.
     * @param array  $female_voices Voices of the current engine, keyed by name.
     * @param array  $male_voices   Voices of the current engine, keyed by name.
     * @return string Escaped <option> HTML, or '' when the voice is listed.
     */
    public static function unavailable_voice_option( string $selected, array $female_voices, array $male_voices ): string {
        if ( '' === $selected || isset( $female_voices[ $selected ] ) || isset( $male_voices[ $selected ] ) ) {
            return '';
        }
        /* translators: %s: stored voice name */
        $label = sprintf( __( '%s (not available)', 'presshub-ai-editor' ), $selected );
        return '<option value="' . esc_attr( $selected ) . '" selected="selected">' . esc_html( $label ) . '</option>';
    }

    public function render_briefing_voice_female_field() {
        $option   = 'presshub_ai_briefing_voice_female';
        $selected = PressHub_AI_Settings_Storage::get_voice_female();
        $synthesizer = class_exists( 'PressHub_AI_Audio_Synthesizer' ) ? new PressHub_AI_Audio_Synthesizer() : null;
        $voices    = $synthesizer ? $synthesizer->get_available_voices( 'gemini-2.5' ) : [];
        $female_voices = $voices['female'] ?? [];
        $male_voices   = $voices['male'] ?? [];
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>">
            <?php echo self::unavailable_voice_option( (string) $selected, $female_voices, $male_voices ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper returns markup it has already escaped. ?>
            <?php if ( ! empty( $female_voices ) ) : ?>
                <optgroup label="<?php echo esc_attr__( 'Female Voices', 'presshub-ai-editor' ); ?>">
                    <?php foreach ( $female_voices as $key => $v ) : ?>
                        <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $selected, $key ); ?>>
                            <?php echo esc_html( $v['label'] ?? $key ); ?>
                        </option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endif; ?>
            <?php if ( ! empty( $male_voices ) ) : ?>
                <optgroup label="<?php echo esc_attr__( 'Male Voices', 'presshub-ai-editor' ); ?>">
                    <?php foreach ( $male_voices as $key => $v ) : ?>
                        <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $selected, $key ); ?>>
                            <?php echo esc_html( $v['label'] ?? $key ); ?>
                        </option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endif; ?>
        </select>
        <p class="description"><?php echo esc_html__( 'Voice persona for Presenter 1. Default: Kore.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_voice_male_field() {
        $option   = 'presshub_ai_briefing_voice_male';
        $selected = PressHub_AI_Settings_Storage::get_voice_male();
        $synthesizer = class_exists( 'PressHub_AI_Audio_Synthesizer' ) ? new PressHub_AI_Audio_Synthesizer() : null;
        $voices    = $synthesizer ? $synthesizer->get_available_voices( 'gemini-2.5' ) : [];
        $female_voices = $voices['female'] ?? [];
        $male_voices   = $voices['male'] ?? [];
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>">
            <?php echo self::unavailable_voice_option( (string) $selected, $female_voices, $male_voices ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper returns markup it has already escaped. ?>
            <?php if ( ! empty( $male_voices ) ) : ?>
                <optgroup label="<?php echo esc_attr__( 'Male Voices', 'presshub-ai-editor' ); ?>">
                    <?php foreach ( $male_voices as $key => $v ) : ?>
                        <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $selected, $key ); ?>>
                            <?php echo esc_html( $v['label'] ?? $key ); ?>
                        </option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endif; ?>
            <?php if ( ! empty( $female_voices ) ) : ?>
                <optgroup label="<?php echo esc_attr__( 'Female Voices', 'presshub-ai-editor' ); ?>">
                    <?php foreach ( $female_voices as $key => $v ) : ?>
                        <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $selected, $key ); ?>>
                            <?php echo esc_html( $v['label'] ?? $key ); ?>
                        </option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endif; ?>
        </select>
        <p class="description"><?php echo esc_html__( 'Voice persona for Presenter 2. Default: Fenrir.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_voice_tertiary_field() {
        $option   = 'presshub_ai_briefing_voice_tertiary';
        $selected = PressHub_AI_Settings_Storage::get_voice_tertiary();
        $synthesizer = class_exists( 'PressHub_AI_Audio_Synthesizer' ) ? new PressHub_AI_Audio_Synthesizer() : null;
        $voices    = $synthesizer ? $synthesizer->get_available_voices( 'gemini-2.5' ) : [];
        $female_voices = $voices['female'] ?? [];
        $male_voices   = $voices['male'] ?? [];
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>">
            <?php echo self::unavailable_voice_option( (string) $selected, $female_voices, $male_voices ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper returns markup it has already escaped. ?>
            <?php if ( ! empty( $male_voices ) ) : ?>
                <optgroup label="<?php echo esc_attr__( 'Male Voices', 'presshub-ai-editor' ); ?>">
                    <?php foreach ( $male_voices as $key => $v ) : ?>
                        <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $selected, $key ); ?>>
                            <?php echo esc_html( $v['label'] ?? $key ); ?>
                        </option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endif; ?>
            <?php if ( ! empty( $female_voices ) ) : ?>
                <optgroup label="<?php echo esc_attr__( 'Female Voices', 'presshub-ai-editor' ); ?>">
                    <?php foreach ( $female_voices as $key => $v ) : ?>
                        <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $selected, $key ); ?>>
                            <?php echo esc_html( $v['label'] ?? $key ); ?>
                        </option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endif; ?>
        </select>
        <p class="description"><?php echo esc_html__( 'Voice persona for Presenter 3. Default: Puck.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_voice_speed_field() {
        $option = 'presshub_ai_briefing_voice_speed';
        $value  = (float) get_option( $option, 1.0 );
        ?>
        <input type="number" min="0.85" max="1.25" step="0.05" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Speaking rate multiplier (0.85 to 1.25). Default 1.00.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_voice_pitch_field() {
        $option = 'presshub_ai_briefing_voice_pitch';
        $value  = (float) get_option( $option, 0.0 );
        ?>
        <input type="number" min="-4.0" max="4.0" step="0.5" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Voice pitch adjustment (-4.0 to 4.0 semitones). Default 0.0.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_tts_request_mode_field() {
        $option  = 'presshub_ai_briefing_tts_request_mode';
        $value   = PressHub_AI_Settings_Storage::get_briefing_tts_request_mode();
        $choices = [
            'per_turn'   => __( 'One request per turn (best quality)', 'presshub-ai-editor' ),
            'same_voice' => __( 'Join back-to-back lines by the same voice', 'presshub-ai-editor' ),
            'two_voices' => __( 'Two voices per request (paused: joins lines by the same voice)', 'presshub-ai-editor' ),
        ];
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>">
            <?php foreach ( $choices as $key => $label ) : ?>
                <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $value, $key ); ?>><?php echo esc_html( $label ); ?></option>
            <?php endforeach; ?>
        </select>
        <p class="description">
            <?php echo esc_html__( 'A temporary way to stay under a low daily Gemini speech limit. One request per turn sends each line on its own (about 40 requests for an episode). Joining back-to-back lines by the same voice saves a few, and is the big saving with one host. Two voices per request sends a few turns of both hosts at once, with the host names kept in the text so Gemini gives each line the right voice: about 8 to 10 requests for an episode, for the Greek podcast and its translations. It needs two hosts with two different voices; otherwise lines by the same voice are joined. Paused since 2.76.1: Gemini now rejects these requests, so this choice joins lines by the same voice until a request Gemini accepts is proven. A joined request that fails or comes back cut short is voiced again turn by turn. Listen to an episode before you rely on it, and go back to one request per turn once your Google limit is raised. Default: one request per turn.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_briefing_tts_request_max_chars_field() {
        $option = 'presshub_ai_briefing_tts_request_max_chars';
        $value  = PressHub_AI_Settings_Storage::get_briefing_tts_request_max_chars();
        ?>
        <input type="number" min="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::TTS_REQUEST_MAX_CHARS_MIN ); ?>" max="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::TTS_REQUEST_MAX_CHARS_MAX ); ?>" step="100" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description">
            <?php echo esc_html( sprintf(
                /* translators: 1: smallest value, 2: largest value, 3: default */
                __( 'Most characters of script in one joined request (%1$d to %2$d). Shorter requests keep the voices steadier; longer ones save more requests. Only used when lines are joined. Default: %3$d.', 'presshub-ai-editor' ),
                PressHub_AI_Settings_Storage::TTS_REQUEST_MAX_CHARS_MIN,
                PressHub_AI_Settings_Storage::TTS_REQUEST_MAX_CHARS_MAX,
                PressHub_AI_Settings_Storage::TTS_REQUEST_MAX_CHARS_DEFAULT
            ) ); ?>
        </p>
        <?php
    }

    public function render_tts_pronunciations_field() {
        $option = 'presshub_ai_tts_pronunciations';
        $value  = class_exists( 'PressHub_AI_TTS_Pronunciations' ) ? PressHub_AI_TTS_Pronunciations::get() : '';
        ?>
        <textarea name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" rows="6" class="large-text code" placeholder="<?php echo esc_attr( "Brexit = Μπρέξιτ\nCERN = Σερν\nen: Paphos = Pafos" ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
        <p class="description">
            <?php echo esc_html__( 'Words the voice gets wrong, one per line as word = how to say it (for example Brexit = Μπρέξιτ, or the word with the stress where it should be). Start a line with a language code (el, en, tr) and a colon to use it only in that language; lines starting with # are notes.', 'presshub-ai-editor' ); ?>
            <br />
            <?php echo esc_html__( 'Used only for what the voice reads: podcasts, shorts and TikTok narration. Captions, slides and the saved script keep the real spelling. Whole words match, in any case. Try a line with the speech test below after saving.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_briefing_tts_turn_pause_ms_field() {
        $option = 'presshub_ai_briefing_tts_turn_pause_ms';
        $value  = PressHub_AI_Settings_Storage::get_briefing_tts_turn_pause_ms();
        ?>
        <input type="number" min="0" max="2000" step="50" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description">
            <?php echo esc_html__( 'Silence duration in milliseconds inserted between consecutive dialogue turns (0 to 2000 ms). Default 250 ms.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_podcast_mp3_bitrate_field() {
        $option = 'presshub_ai_podcast_mp3_bitrate';
        $value  = PressHub_AI_Settings_Storage::get_podcast_mp3_bitrate();
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>">
            <?php foreach ( PressHub_AI_Settings_Storage::PODCAST_MP3_BITRATES as $kbps ) : ?>
                <option value="<?php echo esc_attr( (string) $kbps ); ?>" <?php selected( $value, $kbps ); ?>><?php echo esc_html( sprintf( /* translators: %d: bitrate in kbps */ __( '%d kbps', 'presshub-ai-editor' ), $kbps ) ); ?></option>
            <?php endforeach; ?>
        </select>
        <p class="description">
            <?php echo esc_html__( 'Quality of the MP3 podcast files, in kbps. 64 kbps is clear for speech: about 5 MB for 11 minutes. Default: 64 kbps.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_briefing_tts_topic_pause_ms_field() {
        $option = 'presshub_ai_briefing_tts_topic_pause_ms';
        $value  = PressHub_AI_Settings_Storage::get_briefing_tts_topic_pause_ms();
        ?>
        <input type="number" min="0" max="5000" step="50" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description">
            <?php echo esc_html__( 'Silence duration in milliseconds inserted between podcast topics during audio stitching (0 to 5000 ms). Default 600 ms.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_briefing_tts_request_delay_ms_field() {
        $option = 'presshub_ai_briefing_tts_request_delay_ms';
        $value  = PressHub_AI_Settings_Storage::get_briefing_tts_request_delay_ms();
        ?>
        <input type="number" min="0" max="5000" step="50" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description">
            <?php echo esc_html__( 'Throttle delay in milliseconds between consecutive TTS API requests to prevent rate limiting (0 to 5000 ms). Default 250 ms.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_briefing_tts_max_retries_field() {
        $option = 'presshub_ai_briefing_tts_max_retries';
        $value  = PressHub_AI_Settings_Storage::get_briefing_tts_max_retries();
        ?>
        <input type="number" min="0" max="5" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description">
            <?php echo esc_html__( 'Maximum automatic retries upon encountering HTTP 429 rate limit or 5xx server errors during synthesis (0 to 5). Default 2.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_briefing_tts_retry_backoff_ms_field() {
        $option = 'presshub_ai_briefing_tts_retry_backoff_ms';
        $value  = PressHub_AI_Settings_Storage::get_briefing_tts_retry_backoff_ms();
        ?>
        <input type="number" min="500" max="15000" step="500" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description">
            <?php echo esc_html__( 'Initial exponential backoff duration in milliseconds before retrying a failed speech request (500 to 15000 ms). Default 2000 ms. Used for 5xx and connection errors, and for a 429 that carries no retry delay.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_briefing_tts_requests_per_minute_field() {
        $option = 'presshub_ai_briefing_tts_requests_per_minute';
        $value  = PressHub_AI_Settings_Storage::get_briefing_tts_requests_per_minute();
        ?>
        <input type="number" min="0" max="600" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description">
            <?php echo esc_html__( 'Maximum Gemini speech requests per model per minute, shared by podcast synthesis, TikTok narration and the test button. Synthesis waits instead of exceeding it. Set it just below your Google AI Studio limit (Tier 1: 10). 0 disables pacing. Default 9.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_briefing_tts_max_retry_wait_ms_field() {
        $option = 'presshub_ai_briefing_tts_max_retry_wait_ms';
        $value  = PressHub_AI_Settings_Storage::get_briefing_tts_max_retry_wait_ms();
        ?>
        <input type="number" min="1000" max="120000" step="1000" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description">
            <?php echo esc_html__( 'When Gemini answers 429 with a retry delay ("Please retry in 43s"), synthesis waits that long before retrying, up to this cap (1000 to 120000 ms). Default 60000 ms. Per-day quota errors are never retried.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_briefing_tts_cron_retry_delay_min_field() {
        $option = 'presshub_ai_briefing_tts_cron_retry_delay_min';
        $value  = PressHub_AI_Settings_Storage::get_briefing_tts_cron_retry_delay_min();
        ?>
        <input type="number" min="0" max="120" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description">
            <?php echo esc_html__( 'If scheduled audio synthesis fails, retry it once after this many minutes. Turns already synthesized are reused from the cache. Not retried for configuration errors or a per-day quota. 0 disables. Default 5.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_briefing_tts_style_field() {
        $option      = 'presshub_ai_briefing_tts_style';
        $selected    = (string) get_option( $option, PressHub_AI_Settings_Migration::default_briefing_tts_style() );
        $synthesizer = class_exists( 'PressHub_AI_Audio_Synthesizer' ) ? new PressHub_AI_Audio_Synthesizer() : null;
        $styles      = $synthesizer ? $synthesizer->get_available_styles() : [];
        if ( empty( $styles ) ) {
            $styles = [
                'formal'      => [ 'label' => __( 'Formal & Broadcast (Επίσημο & Επαγγελματικό)', 'presshub-ai-editor' ) ],
                'natural'     => [ 'label' => __( 'Natural & Warm (Φυσικό & Φιλικό)', 'presshub-ai-editor' ) ],
                'cheerful'    => [ 'label' => __( 'Cheerful & Bright (Χαρούμενο & Φωτεινό)', 'presshub-ai-editor' ) ],
                'storyteller' => [ 'label' => __( 'Storyteller & Narrative (Αφήγηση & Παραμύθι)', 'presshub-ai-editor' ) ],
                'calm'        => [ 'label' => __( 'Calm & Soothing (Ήρεμο & Γαλήνιο)', 'presshub-ai-editor' ) ],
                'dramatic'    => [ 'label' => __( 'Dramatic & Intense (Δραματικό & Έντονο)', 'presshub-ai-editor' ) ],
                'poetic'      => [ 'label' => __( 'Poetic & Lyrical (Ποιητικό & Λυρικό)', 'presshub-ai-editor' ) ],
                'epic'        => [ 'label' => __( 'Epic & Classical (Επικό & Αρχαιοπρεπές)', 'presshub-ai-editor' ) ],
                'whisper'     => [ 'label' => __( 'Gentle Whisper (Ψίθυρος)', 'presshub-ai-editor' ) ],
                'energetic'   => [ 'label' => __( 'Energetic & Dynamic (Δυναμικό & Ενθουσιώδες)', 'presshub-ai-editor' ) ],
                'custom'      => [ 'label' => __( 'Custom Prompt Instruction (Προσαρμοσμένη Οδηγία)', 'presshub-ai-editor' ) ],
            ];
        }
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>">
            <?php foreach ( $styles as $key => $style ) : ?>
                <option value="<?php echo esc_attr( $key ); ?>" <?php echo $selected === $key ? 'selected="selected"' : ''; ?>>
                    <?php echo esc_html( $style['label'] ?? ucfirst( $key ) ); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <p class="description"><?php echo esc_html__( 'Select emotional tone and delivery cadence for Gemini audio speech synthesis (logosAI system).', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_tts_custom_style_field() {
        $option = 'presshub_ai_briefing_tts_custom_style';
        $value  = (string) get_option( $option, PressHub_AI_Settings_Migration::default_briefing_tts_custom_style() );
        ?>
        <textarea name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" rows="3" class="large-text" placeholder="<?php echo esc_attr__( 'e.g. Say in an energetic, radio-broadcaster style with rapid pace and enthusiasm in Greek:', 'presshub-ai-editor' ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
        <p class="description"><?php echo esc_html__( 'Custom prompt prefix prepended before spoken text when Style is set to "Custom Prompt Instruction".', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_tts_payload_mode_field() {
        $option   = 'presshub_ai_briefing_tts_payload_mode';
        $selected = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_tts_payload_mode() : 'structured';
        $modes    = [
            'structured'         => [
                'label' => __( 'Official Gemini 3.8 TTS REST Standard (speech_metadata.style) — Recommended', 'presshub-ai-editor' ),
                'desc'  => __( 'Strictly adheres to Google\'s Gemini 3.8 TTS REST specification. Turn-level speech_metadata controls style, speed, and pitch without top-level system instructions. Verbatim dialogue in parts eliminates prompt narration.', 'presshub-ai-editor' ),
            ],
            'hybrid_instruction' => [
                'label' => __( 'Hybrid / System Instruction Override (speech_metadata + systemInstruction)', 'presshub-ai-editor' ),
                'desc'  => __( 'Sends turn-level speech_metadata AND passes a top-level systemInstruction directive block with {speaker1}, {speaker2}, {speed}, and {pitch} placeholders resolved.', 'presshub-ai-editor' ),
            ],
            'legacy'             => [
                'label' => __( 'Legacy Prepended Instruction (instruction text prepended before script — Deprecated)', 'presshub-ai-editor' ),
                'desc'  => __( 'Old format: prepends prompt instruction directly into script text. (Note: May be read aloud by Gemini 3.8 TTS models).', 'presshub-ai-editor' ),
            ],
        ];
        if ( ! isset( $modes[ $selected ] ) ) {
            $selected = 'structured';
        }
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" class="regular-text">
            <?php foreach ( $modes as $key => $mode ) : ?>
                <option value="<?php echo esc_attr( $key ); ?>" <?php echo $selected === $key ? 'selected="selected"' : ''; ?>>
                    <?php echo esc_html( $mode['label'] ); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <p class="description">
            <?php echo esc_html__( 'Controls how prompts, delivery instructions, speaker personas, speed, and pitch are formatted when calling the Gemini Speech API.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    public function render_briefing_tts_system_instruction_field() {
        $option  = 'presshub_ai_briefing_tts_system_instruction';
        $current = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_briefing_tts_system_instruction() : '';
        $default = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::default_briefing_tts_system_instruction() : '';
        ?>
        <textarea name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" rows="5" class="large-text code" placeholder="<?php echo esc_attr( $default ); ?>"><?php echo esc_textarea( $current ); ?></textarea>
        <p class="description">
            <?php echo esc_html__( 'System instruction template passed to the Gemini model for speech synthesis. Leave empty to use the built-in external default template.', 'presshub-ai-editor' ); ?>
            <br />
            <strong><?php echo esc_html__( 'Supported placeholders:', 'presshub-ai-editor' ); ?></strong> <code>{style_instruction}</code>, <code>{speed}</code>, <code>{pitch}</code>, <code>{speaker1}</code>, <code>{speaker2}</code>.
        </p>
        <p>
            <button type="button" class="button button-secondary" id="presshub-restore-default-tts-instruction" data-default="<?php echo esc_attr( $default ); ?>">
                <?php echo esc_html__( 'Restore Default System Instruction', 'presshub-ai-editor' ); ?>
            </button>
        </p>
        <?php
    }

    public function render_gemini_tts_tester() {
        require_once __DIR__ . '/class-api-client.php';
        $client       = new PressHub_AI_API_Client();
        $initial_text = "[Presenter 1]: Καλημέρα σας από το PressHub AI. Αυτή είναι μια ζωντανή δοκιμή παραγωγής φωνής.\n\n[Presenter 2]: Επιβεβαιώνουμε τη φυσική ροή του διαλόγου, το ρυθμό εκφώνησης και τον επαγγελματικό τόνο.";
        $p1_voice     = PressHub_AI_Settings_Storage::get_voice_female();
        $p2_voice     = PressHub_AI_Settings_Storage::get_voice_male();
        $multi_speakers = [
            [
                'speaker'     => 'Presenter 1',
                'voiceConfig' => [
                    'prebuiltVoiceConfig' => [ 'voiceName' => $p1_voice ],
                ],
            ],
            [
                'speaker'     => 'Presenter 2',
                'voiceConfig' => [
                    'prebuiltVoiceConfig' => [ 'voiceName' => $p2_voice ],
                ],
            ],
        ];
        $initial_payload = $client->build_gemini_tts_request_body(
            $initial_text,
            $p1_voice,
            true,
            $multi_speakers,
            PressHub_AI_Settings_Storage::get_briefing_tts_style(),
            PressHub_AI_Settings_Storage::get_voice_speed(),
            PressHub_AI_Settings_Storage::get_voice_pitch(),
            PressHub_AI_Settings_Storage::get_briefing_tts_payload_mode(),
            PressHub_AI_Settings_Storage::get_briefing_tts_system_instruction()
        );
        $initial_json = wp_json_encode( $initial_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        ?>
        <div class="ph-margin-top-25px ph-padding-20px ph-background-fff ph-border-1px-solid-ccd0d4 ph-border-radius-6px ph-box-shadow-0-1px-3px-rgba-0-0-0-0_05 presshub-tts-tester-card" id="presshub-tts-tester-card">
            <div class="ph-display-flex ph-align-items-center ph-justify-content-space-between ph-margin-bottom-15px ph-border-bottom-1px-solid-e2e4e7 ph-padding-bottom-12px ph-flex-wrap-wrap ph-gap-10px">
                <div>
                    <h3 class="ph-margin-0-0-5px-0 ph-font-size-16px ph-display-flex ph-align-items-center ph-gap-8px">
                        <span class="ph-color-2271b1 dashicons dashicons-format-audio"></span>
                        <?php echo esc_html__( 'Gemini Speech API JSON Payload Inspector & Live Audio Tester', 'presshub-ai-editor' ); ?>
                    </h3>
                    <p class="ph-margin-0 description">
                        <?php echo esc_html__( 'Inspect the exact JSON request sent to Gemini (gemini-3.8-flash-lite-tts / native audio) and test speech synthesis with the selected voice personas, speed, pitch, and delivery style.', 'presshub-ai-editor' ); ?>
                    </p>
                </div>
                <div class="ph-display-flex ph-align-items-center ph-gap-8px">
                    <button type="button" class="button button-secondary" id="presshub-preview-tts-payload-btn">
                        <span class="ph-vertical-align-text-top dashicons dashicons-visibility"></span>
                        <?php echo esc_html__( 'Update JSON Preview', 'presshub-ai-editor' ); ?>
                    </button>
                    <button type="button" class="button button-primary" id="presshub-test-tts-btn">
                        <span class="ph-vertical-align-text-top dashicons dashicons-controls-play"></span>
                        <?php echo esc_html__( 'Test Speech Synthesis', 'presshub-ai-editor' ); ?>
                    </button>
                </div>
            </div>

            <!-- Test Options & Dialogue Editor -->
            <div class="ph-display-grid ph-grid-template-columns-1fr-1fr ph-gap-20px ph-margin-bottom-15px">
                <div>
                    <label for="presshub-tts-test-text" class="ph-font-weight-600 ph-display-block ph-margin-bottom-5px">
                        <?php echo esc_html__( 'Test Dialogue Script:', 'presshub-ai-editor' ); ?>
                    </label>
                    <textarea id="presshub-tts-test-text" rows="4" class="ph-font-family-monospace ph-font-size-13px large-text" placeholder="<?php echo esc_attr__( 'Enter test script or leave empty for default Greek dialogue...', 'presshub-ai-editor' ); ?>"><?php echo esc_textarea( $initial_text ); ?></textarea>
                    <div class="ph-display-flex ph-gap-15px ph-margin-top-8px ph-align-items-center">
                        <label>
                            <input type="radio" name="presshub_tts_test_hosts" value="2" checked="checked" />
                            <?php echo esc_html__( '2 Hosts (Presenter 1 & 2)', 'presshub-ai-editor' ); ?>
                        </label>
                        <label>
                            <input type="radio" name="presshub_tts_test_hosts" value="1" />
                            <?php echo esc_html__( 'Single Host (Presenter 1)', 'presshub-ai-editor' ); ?>
                        </label>
                    </div>
                </div>

                <div>
                    <label class="ph-font-weight-600 ph-display-block ph-margin-bottom-5px">
                        <?php echo esc_html__( 'Live Synthesis Audio Player & Status:', 'presshub-ai-editor' ); ?>
                    </label>
                    <div id="presshub-tts-player-wrap" class="ph-background-f6f7f7 ph-border-1px-solid-dcdcde ph-border-radius-4px ph-padding-15px ph-min-height-90px ph-display-flex ph-flex-direction-column ph-justify-content-center">
                        <div id="presshub-tts-test-idle" class="ph-color-646970 ph-font-size-13px ph-text-align-center">
                            <?php echo esc_html__( 'Click "Test Speech Synthesis" above to generate sample audio using the configured Gemini model, voices, speed, pitch, and style.', 'presshub-ai-editor' ); ?>
                        </div>
                        <div id="presshub-tts-test-loading" class="ph-display-none ph-text-align-center">
                            <span class="ph-float-none ph-margin-0-5px-0-0 spinner is-active"></span>
                            <span class="ph-font-weight-500 ph-color-2271b1"><?php echo esc_html__( 'Synthesizing speech via Gemini API...', 'presshub-ai-editor' ); ?></span>
                        </div>
                        <div id="presshub-tts-test-result" class="ph-display-none">
                            <audio id="presshub-tts-test-audio-player" controls class="ph-width-100pct ph-margin-bottom-8px"></audio>
                            <div class="ph-display-flex ph-justify-content-space-between ph-align-items-center ph-font-size-12px ph-color-50575e">
                                <span id="presshub-tts-test-metrics"></span>
                                <a id="presshub-tts-download-link" href="#" download="gemini-tts-test.wav" class="ph-display-none button button-small">
                                    <?php echo esc_html__( 'Download Audio (WAV)', 'presshub-ai-editor' ); ?>
                                </a>
                            </div>
                        </div>
                        <div id="presshub-tts-test-error" class="ph-display-none ph-margin-8px-0-0-0 notice notice-error inline">
                            <p class="ph-margin-4px-0 ph-font-size-12px"></p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Full JSON Request Body Inspection -->
            <div>
                <div class="ph-display-flex ph-justify-content-space-between ph-align-items-center ph-margin-bottom-6px">
                    <label for="presshub-tts-payload-preview" class="ph-font-weight-600 ph-font-size-13px">
                        <?php echo esc_html__( 'Complete JSON Message Sent to Gemini Speech Endpoint:', 'presshub-ai-editor' ); ?>
                    </label>
                    <button type="button" class="button button-small" id="presshub-copy-tts-json-btn">
                        <?php echo esc_html__( 'Copy JSON', 'presshub-ai-editor' ); ?>
                    </button>
                </div>
                <pre id="presshub-tts-payload-preview" class="ph-background-1e1e1e ph-color-d4d4d4 ph-padding-12px-15px ph-border-radius-4px ph-max-height-380px ph-overflow-y-auto ph-font-family-consolas-monaco-monospace ph-font-size-12px ph-line-height-1_5 ph-margin-0 ph-white-space-pre-wrap ph-word-break-break-all"><?php echo esc_html( $initial_json ); ?></pre>
            </div>
        </div>
        <?php
    }

    public function render_briefing_text_category_field() {
        $option   = 'presshub_ai_briefing_text_category';
        $selected = (int) get_option( $option, 0 );
        if ( function_exists( 'wp_dropdown_categories' ) ) {
            wp_dropdown_categories( [
                'taxonomy'          => 'category',
                'hide_empty'        => false,
                'name'              => $option,
                'id'                => $option,
                'selected'          => $selected,
                'hierarchical'      => true,
                'show_option_none'  => __( 'None (Default Category)', 'presshub-ai-editor' ),
                'option_none_value' => '0',
                'class'             => 'presshub-category-dropdown',
            ] );
        } else {
            // Simple fallback for unit tests where WordPress functions are unavailable
            echo '<select name="' . esc_attr( $option ) . '" id="' . esc_attr( $option ) . '" class="presshub-category-dropdown">';
            echo '<option value="0">' . esc_html__( 'None (Default Category)', 'presshub-ai-editor' ) . '</option>';
            echo '</select>';
        }
        echo '<p class="description">' . esc_html__( 'WordPress post category assigned to text briefing posts.', 'presshub-ai-editor' ) . '</p>';
    }

    public function render_briefing_podcast_category_field() {
        $option   = 'presshub_ai_briefing_podcast_category';
        $selected = (int) get_option( $option, 0 );
        if ( function_exists( 'wp_dropdown_categories' ) ) {
            wp_dropdown_categories( [
                'taxonomy'          => 'category',
                'hide_empty'        => false,
                'name'              => $option,
                'id'                => $option,
                'selected'          => $selected,
                'hierarchical'      => true,
                'show_option_none'  => __( 'None (Default Category)', 'presshub-ai-editor' ),
                'option_none_value' => '0',
                'class'             => 'presshub-category-dropdown',
            ] );
        } else {
            // Simple fallback for unit tests where WordPress functions are unavailable
            echo '<select name="' . esc_attr( $option ) . '" id="' . esc_attr( $option ) . '" class="presshub-category-dropdown">';
            echo '<option value="0">' . esc_html__( 'None (Default Category)', 'presshub-ai-editor' ) . '</option>';
            echo '</select>';
        }
        echo '<p class="description">' . esc_html__( 'WordPress post category assigned to synthesized podcast posts.', 'presshub-ai-editor' ) . '</p>';
    }


    /** #429: Web search provider for daily research articles. */
    public function render_research_search_mode_field() {
        $option = 'presshub_ai_research_search_mode';
        $value  = PressHub_AI_Settings_Storage::get_research_search_mode();
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>">
            <option value="gemini_search" <?php echo 'gemini_search' === $value ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'Gemini Search Grounding', 'presshub-ai-editor' ); ?></option>
            <option value="deepseek_search_api" <?php echo 'deepseek_search_api' === $value ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'DeepSeek Search API', 'presshub-ai-editor' ); ?></option>
            <option value="deepseek_web_tools" <?php echo 'deepseek_web_tools' === $value ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'DeepSeek Web Tools', 'presshub-ai-editor' ); ?></option>
        </select>
        <p class="description"><?php echo esc_html__( 'Which web search provider research articles use. The Web research provider in AI models must match this choice; DeepSeek Web Tools needs the deepseek-flash model. Default: Gemini Search Grounding.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #462: Web search languages (fixed list) as checkboxes. */
    public function render_research_search_languages_field() {
        $option   = 'presshub_ai_research_search_languages';
        $selected = PressHub_AI_Settings_Storage::get_research_search_languages();
        $labels   = [
            'el' => __( 'Greek', 'presshub-ai-editor' ),
            'en' => __( 'English', 'presshub-ai-editor' ),
            'tr' => __( 'Turkish', 'presshub-ai-editor' ),
        ];
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>[]" value="" />
        <?php foreach ( PressHub_AI_Settings_Storage::research_search_languages() as $code ) : ?>
            <label for="<?php echo esc_attr( $option . '_' . $code ); ?>">
                <input type="checkbox" name="<?php echo esc_attr( $option ); ?>[]" id="<?php echo esc_attr( $option . '_' . $code ); ?>" value="<?php echo esc_attr( $code ); ?>" <?php checked( in_array( $code, $selected, true ) ); ?> />
                <?php echo esc_html( $labels[ $code ] ?? $code ); ?>
            </label>
        <?php endforeach; ?>
        <p class="description"><?php echo esc_html__( 'Guidance, not a hard limit: preferred languages to search across in native terms. Default: Greek, English and Turkish.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #462: Allow spare searches in other relevant languages. */
    public function render_research_extra_search_languages_field() {
        $option  = 'presshub_ai_research_extra_search_languages';
        $enabled = PressHub_AI_Settings_Storage::get_research_extra_search_languages();
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
        <label for="<?php echo esc_attr( $option ); ?>">
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="1" <?php checked( true, $enabled ); ?> />
            <?php echo esc_html__( 'Guidance, not a hard limit: encourage spare searches in another relevant language when the story concerns that country; a reason is helpful but not required.', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description"><?php echo esc_html__( 'Extra languages: Arabic, Hebrew, French, German, Russian, Spanish, Italian, Chinese. Default: on.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #462: Most sources kept from one website (1-6). */
    public function render_research_max_sources_per_website_field() {
        $option = 'presshub_ai_research_max_sources_per_website';
        $value  = PressHub_AI_Settings_Storage::get_research_max_sources_per_website();
        ?>
        <input type="number" min="1" max="6" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Guidance, not a hard limit: aim for about this many sources from one website (1 to 6); www. and the bare host count as one. Sources are not dropped for exceeding it. Default: 2.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #462: Minimum source languages per topic (1-3). */
    public function render_research_min_source_languages_field() {
        $option = 'presshub_ai_research_min_source_languages';
        $value  = PressHub_AI_Settings_Storage::get_research_min_source_languages();
        ?>
        <input type="number" min="1" max="3" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Guidance, not a hard limit: aim for at least this many source languages per topic (1 to 3). Fewer is a principle/note, never a topic failure. Default: 1.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #429: Most search queries run for one topic (1-6). */
    public function render_research_max_queries_per_topic_field() {
        $option = 'presshub_ai_research_max_queries_per_topic';
        $value  = PressHub_AI_Settings_Storage::get_research_max_queries_per_topic();
        ?>
        <input type="number" min="1" max="6" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Guidance, not a hard limit: about how many search queries to run for one topic (1 to 6). Queries above it are not rejected or clipped. Default: 3.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #429: Most external sources kept for one topic (2-12). */
    public function render_research_max_sources_per_topic_field() {
        $option = 'presshub_ai_research_max_sources_per_topic';
        $value  = PressHub_AI_Settings_Storage::get_research_max_sources_per_topic();
        ?>
        <input type="number" min="2" max="12" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Guidance, not a hard limit: aim for about this many external sources per topic (2 to 12). Sources are not dropped for exceeding it. Default: 6.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #433: Maximum wait for cached long-term memory recall (0-30 minutes). */
    public function render_research_memory_wait_min_field() {
        $option = 'presshub_ai_research_memory_wait_min';
        $value  = PressHub_AI_Settings_Storage::get_research_memory_wait_min();
        ?>
        <input type="number" min="0" max="30" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'How long PressHub waits, within one shared bound, for cached long-term memory recall and the topic social search before using cached and local material (0 to 30 minutes). 0 uses whatever is cached now. Default: 10.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_research_live_enabled_field() {
        $option = 'presshub_ai_research_live_enabled';
        $value  = PressHub_AI_Settings_Storage::get_research_live_enabled();
        ?>
        <label>
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="1" <?php checked( $value, true ); ?> />
            <?php echo esc_html__( 'Allow ongoing developing current-events research stories to check for updates automatically.', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description"><?php echo esc_html__( 'When on, active ongoing research stories periodically check web search, monitored social accounts, and Trending in Cyprus posts for new developments. Default: off.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_research_live_default_interval_hours_field() {
        $option = 'presshub_ai_research_live_default_interval_hours';
        $value  = PressHub_AI_Settings_Storage::get_research_live_default_interval_hours();
        ?>
        <input type="number" min="1" max="48" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <span class="description"><?php echo esc_html__( 'hours', 'presshub-ai-editor' ); ?></span>
        <p class="description"><?php echo esc_html__( 'Default hours between automatic update checks for an ongoing developing story (1 to 48 hours). Default: 4.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_research_live_max_active_field() {
        $option = 'presshub_ai_research_live_max_active';
        $value  = PressHub_AI_Settings_Storage::get_research_live_max_active();
        ?>
        <input type="number" min="1" max="10" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <span class="description"><?php echo esc_html__( 'stories', 'presshub-ai-editor' ); ?></span>
        <p class="description"><?php echo esc_html__( 'Maximum number of ongoing developing stories that can be active at the same time (1 to 10 stories). Default: 3.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_research_live_auto_pause_idle_checks_field() {
        $option = 'presshub_ai_research_live_auto_pause_idle_checks';
        $value  = PressHub_AI_Settings_Storage::get_research_live_auto_pause_idle_checks();
        ?>
        <input type="number" min="0" max="50" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <span class="description"><?php echo esc_html__( 'checks', 'presshub-ai-editor' ); ?></span>
        <p class="description"><?php echo esc_html__( 'Pause an ongoing story automatically after this many consecutive checks with no new developments (0 to 50 checks; 0 disables auto-pause). Default: 12.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #473: Research Orchestrator turns per article (1-60). */
    public function render_research_orchestrator_max_turns_per_article_field() {
        $option = 'presshub_ai_research_orchestrator_max_turns_per_article';
        $value  = PressHub_AI_Settings_Storage::get_research_orchestrator_max_turns_per_article();
        ?>
        <input type="number" min="1" max="60" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Maximum orchestrator turns for one article across its whole life, including opening stored tool results (1 to 60). Reaching it stops the run and tells the editors. Default: 20.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #473: Research Orchestrator turns per approval round (1-30). */
    public function render_research_orchestrator_max_turns_per_round_field() {
        $option = 'presshub_ai_research_orchestrator_max_turns_per_round';
        $value  = PressHub_AI_Settings_Storage::get_research_orchestrator_max_turns_per_round();
        ?>
        <input type="number" min="1" max="30" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Maximum orchestrator turns for one approval round, kept apart from the per-article limit (1 to 30). Reaching it stops the run and tells the editors. Default: 8.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #473: Estimated cost limit per article in USD (0-100, 0 = no ceiling). */
    public function render_research_max_cost_per_article_field() {
        $option = 'presshub_ai_research_max_cost_per_article';
        $value  = PressHub_AI_Settings_Storage::get_research_max_cost_per_article();
        ?>
        <input type="number" min="0" max="100" step="0.01" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( number_format( (float) $value, 2, '.', '' ) ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Estimated cost ceiling for one article in USD (0 to 100; 0 means no ceiling), measured with the PressHub cost estimator. Reaching it stops the run and tells the editors. Default: 5.00.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #473: Estimated cost limit per day in USD (0-1000, 0 = no ceiling). */
    public function render_research_max_cost_per_day_field() {
        $option = 'presshub_ai_research_max_cost_per_day';
        $value  = PressHub_AI_Settings_Storage::get_research_max_cost_per_day();
        ?>
        <input type="number" min="0" max="1000" step="0.01" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( number_format( (float) $value, 2, '.', '' ) ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Estimated cost ceiling per day across research articles in USD (0 to 1000; 0 means no ceiling). Reaching it stops the run and tells the editors. Default: 50.00.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #474 S2b: Research Orchestrator academic search switch. */
    public function render_research_academic_search_enabled_field() {
        $this->render_switch_field(
            'presshub_ai_research_academic_search_enabled',
            __( 'Academic search', 'presshub-ai-editor' ),
            __( 'Let the Research Orchestrator search OpenAlex and Crossref for scholarly papers as an extra tool. Needs the Academic search connection in Connections while on. Default: on.', 'presshub-ai-editor' )
        );
    }

    /** #474 S2b: Academic search contact email in Connections. */
    public function render_research_academic_contact_email_field() {
        $option = 'presshub_ai_research_academic_contact_email';
        $value  = PressHub_AI_Settings_Storage::get_research_academic_contact_email();
        ?>
        <input type="email" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" autocomplete="email" placeholder="newsroom@example.com" />
        <?php
    }

    /** #474 S2b: OpenAlex API key (masked secret) in Connections. */
    public function render_research_academic_openalex_api_key_field() {
        $has_key = '' !== PressHub_AI_Settings_Storage::get_research_academic_openalex_api_key();
        PressHub_Secret_Field::render( [
            'name'          => 'presshub_ai_research_academic_openalex_api_key',
            'masked'        => $has_key ? '••••••••' : '',
            'remove_name'   => 'presshub_ai_remove_research_academic_openalex_api_key',
            'remove_label'  => __( 'Remove the saved OpenAlex API key', 'presshub-ai-editor' ),
            'placeholder'   => __( 'Paste the OpenAlex API key', 'presshub-ai-editor' ),
            'replace_label' => __( 'Replace key', 'presshub-ai-editor' ),
            'add_label'     => __( 'Add key', 'presshub-ai-editor' ),
        ] );
    }

    /** #429/#564: Full pages fetched per language through the DeepSeek Fetch API (0-5). */
    public function render_research_deepseek_fetch_top_field() {
        $option = 'presshub_ai_research_deepseek_fetch_top';
        $value  = PressHub_AI_Settings_Storage::get_research_deepseek_fetch_top();
        ?>
        <input type="number" min="0" max="5" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'How many of the top sources each language reads through the DeepSeek Fetch API when DeepSeek Search API or the router is used (0 to 5); one page per outlet family counts toward it. Gemini Search Grounding and DeepSeek Web Tools do not use this. Default: 3.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #564: One web search provider or the tier/language router. */
    public function render_research_search_routing_field() {
        $option = 'presshub_ai_research_search_routing';
        $value  = PressHub_AI_Settings_Storage::get_research_search_routing();
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>">
            <option value="single" <?php echo 'single' === $value ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'One provider for every query', 'presshub-ai-editor' ); ?></option>
            <option value="tier_language" <?php echo 'tier_language' === $value ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'Tier and language router (DeepSeek + Gemini)', 'presshub-ai-editor' ); ?></option>
        </select>
        <p class="description"><?php echo esc_html__( 'One provider for every query, or the tier and language router: primary-source and non-Greek queries go to DeepSeek Search API and the rest to Gemini Search Grounding, using the DeepSeek search row in AI models. With only one backend configured the router uses that one. A configured backend that fails stops loudly. Default: one provider.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #564: Largest PDF web page read by the model (65,536 to 20,971,520 bytes). */
    public function render_research_pdf_max_bytes_field() {
        $option = 'presshub_ai_research_pdf_max_bytes';
        $value  = PressHub_AI_Settings_Storage::get_research_pdf_max_bytes();
        ?>
        <input type="number" min="65536" max="20971520" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="regular-text" />
        <p class="description"><?php echo esc_html__( 'Largest PDF web page read by the research model reader in bytes (65,536 to 20,971,520). A larger PDF is dropped and recorded. Default: 5,242,880.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #564: Most pages a research PDF may have (1 to 100). */
    public function render_research_pdf_max_pages_field() {
        $option = 'presshub_ai_research_pdf_max_pages';
        $value  = PressHub_AI_Settings_Storage::get_research_pdf_max_pages();
        ?>
        <input type="number" min="1" max="100" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Most pages a research PDF web page may have before it is dropped and recorded (1 to 100). Default: 20.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #434: Research articles per day (1-5, default 2). */
    public function render_research_articles_count_field() {
        $option = 'presshub_ai_research_articles_count';
        $value  = PressHub_AI_Settings_Storage::get_research_articles_count();
        ?>
        <input type="number" min="1" max="5" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Guidance, not a hard limit: about how many research articles to choose per day (1 to 5). Fewer are allowed on a quiet day and extra topics are not clipped. Default: 2.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #434: Days a research story key may not repeat without a new development (1-60, default 14). */
    public function render_research_articles_dedup_days_field() {
        $option = 'presshub_ai_research_articles_dedup_days';
        $value  = PressHub_AI_Settings_Storage::get_research_articles_dedup_days();
        ?>
        <input type="number" min="1" max="60" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Guidance, not a hard limit: how many days a story key from an earlier research article is treated as a repeat unless the topic names a concrete new development (1 to 60). The Orchestrator decides and may note a departure. Default: 14.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #434: Minimum research article length in words (300-1500, default 450). */
    public function render_research_articles_min_words_field() {
        $option = 'presshub_ai_research_articles_min_words';
        $value  = PressHub_AI_Settings_Storage::get_research_articles_min_words();
        ?>
        <input type="number" min="300" max="1500" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Guidance, not a hard limit: preferred minimum length in words for a research article (300 to 1,500). Must be less than the maximum; leaving the range is a departure note, not a stop. Default: 450.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #434: Maximum research article length in words (400-3000, default 900). */
    public function render_research_articles_max_words_field() {
        $option = 'presshub_ai_research_articles_max_words';
        $value  = PressHub_AI_Settings_Storage::get_research_articles_max_words();
        ?>
        <input type="number" min="400" max="3000" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Guidance, not a hard limit: preferred maximum length in words for a research article (400 to 3,000). Must be greater than the minimum; leaving the range is a departure note, not a stop. Default: 900.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #533: reader-facing AI-assistance note and named sign-off switch (default off). */
    public function render_research_ai_note_enabled_field() {
        $option = 'presshub_ai_research_ai_note_enabled';
        $on     = PressHub_AI_Settings_Storage::get_research_ai_note_enabled();
        ?>
        <label for="<?php echo esc_attr( $option ); ?>">
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="1" <?php checked( true, $on ); ?> />
            <?php echo esc_html__( 'Show the AI-assistance note and named sign-off on newly published research articles', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description"><?php echo esc_html__( 'Adds a short Greek note at the end of each newly published approved research article saying AI helped prepare it and naming the approvers who checked and approved that exact version. Off leaves articles exactly as they are. Default: off.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #533: editable Greek AI-assistance note template (asset default, placeholders, load default). */
    public function render_research_ai_note_template_field() {
        $option  = 'presshub_ai_research_ai_note_template';
        $value   = (string) get_option( $option, '' );
        $default = '';
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        try {
            $default = PressHub_AI_Prompt_Loader::get_research_ai_note_template();
        } catch ( \Throwable $e ) {
            $default = '';
        }
        ?>
        <textarea name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" rows="5" class="large-text code" placeholder="<?php echo esc_attr__( 'Leave empty to use the built-in default note...', 'presshub-ai-editor' ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
        <p>
            <button type="button" class="button button-secondary presshub-show-default-prompt" data-target="<?php echo esc_attr( $option ); ?>" data-default="<?php echo esc_attr( $default ); ?>"><?php echo esc_html__( 'Load default template', 'presshub-ai-editor' ); ?></button>
            <button type="button" class="button button-secondary presshub-reset-prompt" data-target="<?php echo esc_attr( $option ); ?>" data-default=""><?php echo esc_html__( 'Clear', 'presshub-ai-editor' ); ?></button>
        </p>
        <p class="description"><?php echo esc_html__( 'Greek reader-facing note template. Placeholders: {editors} (approver display names), {date} (approval date), {ai_page_link} (chosen AI-use page; its line is left out when no page is chosen). Empty uses the built-in default note.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #533: optional published WordPress page for the AI-use link (0 = none). */
    public function render_research_ai_note_page_id_field() {
        $option   = 'presshub_ai_research_ai_note_page_id';
        $selected = PressHub_AI_Settings_Storage::get_research_ai_note_page_id();
        $pages    = class_exists( 'PressHub_AI_Research_Articles' ) ? PressHub_AI_Research_Articles::ai_note_page_options() : [];
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>">
            <option value="0" <?php selected( $selected, 0 ); ?>><?php echo esc_html__( 'No AI-use page link', 'presshub-ai-editor' ); ?></option>
            <?php foreach ( $pages as $page_id => $page_title ) : ?>
                <option value="<?php echo esc_attr( (string) $page_id ); ?>" <?php selected( $selected, (int) $page_id ); ?>><?php echo esc_html( $page_title ); ?></option>
            <?php endforeach; ?>
        </select>
        <p class="description"><?php echo esc_html__( 'Optional published WordPress page explaining how the site uses AI. When chosen, the note links to it. 0 or none leaves the link out. Default: none.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #534: editable Greek correction notice template (asset default, placeholders, load default). */
    public function render_research_correction_notice_template_field() {
        $this->render_research_notice_template_field(
            'presshub_ai_research_correction_notice_template',
            'Correction notice template',
            'Correction',
            'Placeholders: {date} (site date), {text} (the editor explanation). Editor edits the prefilled notice in the article box; the date is filled from site time when the box opens.',
            static function () {
                if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
                    require_once __DIR__ . '/class-prompt-loader.php';
                }
                return PressHub_AI_Prompt_Loader::get_research_correction_notice_template();
            }
        );
    }

    /** #534: editable Greek update notice template (asset default, placeholders, load default). */
    public function render_research_update_notice_template_field() {
        $this->render_research_notice_template_field(
            'presshub_ai_research_update_notice_template',
            'Update notice template',
            'Update',
            'Placeholders: {date} (site date), {text} (the editor explanation). Editor edits the prefilled notice in the article box; the date is filled from site time when the box opens.',
            static function () {
                if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
                    require_once __DIR__ . '/class-prompt-loader.php';
                }
                return PressHub_AI_Prompt_Loader::get_research_update_notice_template();
            }
        );
    }

    /** Shared renderer for the two #534 notice templates: plain textarea, Load default template, Clear. */
    private function render_research_notice_template_field( string $option, string $label, string $kind, string $description, callable $default_loader ): void {
        $value   = (string) get_option( $option, '' );
        $default = '';
        try {
            $default = trim( (string) call_user_func( $default_loader ) );
        } catch ( \Throwable $e ) {
            $default = '';
        }
        ?>
        <textarea name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" rows="3" class="large-text code" placeholder="<?php echo esc_attr( sprintf( /* translators: %s: notice kind, Correction or Update */ __( 'Leave empty to use the built-in %s notice...', 'presshub-ai-editor' ), strtolower( $kind ) ) ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
        <p>
            <button type="button" class="button button-secondary presshub-show-default-prompt" data-target="<?php echo esc_attr( $option ); ?>" data-default="<?php echo esc_attr( $default ); ?>"><?php echo esc_html__( 'Load default template', 'presshub-ai-editor' ); ?></button>
            <button type="button" class="button button-secondary presshub-reset-prompt" data-target="<?php echo esc_attr( $option ); ?>" data-default=""><?php echo esc_html__( 'Clear', 'presshub-ai-editor' ); ?></button>
        </p>
        <p class="description"><?php echo esc_html( $description ); ?></p>
        <?php
    }

    /** #434: Topic chooser prompt (asset default, editable, version history, load default). */
    public function render_research_topic_prompt_field() {        $option  = 'presshub_ai_research_topic_prompt';
        $value   = (string) get_option( $option, '' );
        $default = '';
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        try {
            $default = PressHub_AI_Prompt_Loader::get_research_topic_selector_prompt();
        } catch ( \Throwable $e ) {
            $default = '';
        }
        ?>
        <textarea name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" rows="8" class="large-text code" placeholder="<?php echo esc_attr__( 'Leave empty to use the built-in topic chooser instructions...', 'presshub-ai-editor' ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
        <p>
            <button type="button" class="button button-secondary presshub-show-default-prompt" data-target="<?php echo esc_attr( $option ); ?>" data-default="<?php echo esc_attr( $default ); ?>"><?php echo esc_html__( 'Load default template', 'presshub-ai-editor' ); ?></button>
            <button type="button" class="button button-secondary presshub-reset-prompt" data-target="<?php echo esc_attr( $option ); ?>" data-default=""><?php echo esc_html__( 'Clear', 'presshub-ai-editor' ); ?></button>
        </p>
        <p class="description"><?php echo esc_html__( 'Editable system prompt for the research article topic chooser, with numbered history, comparison and restore. Empty uses the built-in default from the prompt asset.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #536 slice 1: editorial principles for the Research Orchestrator (asset default, editable, plain text). */
    public function render_research_principles_field() {
        $option  = 'presshub_ai_research_principles';
        $value   = (string) get_option( $option, '' );
        $default = '';
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        try {
            $default = PressHub_AI_Prompt_Loader::get_research_editorial_principles();
        } catch ( \Throwable $e ) {
            $default = '';
        }
        ?>
        <textarea name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" rows="10" class="large-text code" placeholder="<?php echo esc_attr__( 'Leave empty to use the built-in editorial principles...', 'presshub-ai-editor' ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
        <p>
            <button type="button" class="button button-secondary presshub-show-default-prompt" data-target="<?php echo esc_attr( $option ); ?>" data-default="<?php echo esc_attr( $default ); ?>"><?php echo esc_html__( 'Load default template', 'presshub-ai-editor' ); ?></button>
            <button type="button" class="button button-secondary presshub-reset-prompt" data-target="<?php echo esc_attr( $option ); ?>" data-default=""><?php echo esc_html__( 'Clear', 'presshub-ai-editor' ); ?></button>
        </p>
        <p class="description"><?php echo esc_html__( 'Plain-text editorial guidance the Research Orchestrator weighs on every call. It never overrides the hard code checks. Empty uses the built-in default from the prompt asset.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #536 slice 1: character budget for the editorial principles sent to the Orchestrator (500-10000, default 4000). */
    public function render_research_principles_max_chars_field() {
        $option = 'presshub_ai_research_principles_max_chars';
        $value  = PressHub_AI_Settings_Storage::get_research_principles_max_chars();
        ?>
        <input type="number" min="500" max="10000" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Most characters of the editorial principles sent to the Research Orchestrator on each call (500 to 10,000). Longer text is cut and the cut is recorded. Default: 4,000.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #536 slice 2: character budget for the article draft reviewed against the principles (2000-30000, default 12000). */
    /** #536 slice 4: most accepted lessons considered for one Orchestrator call (1-50, default 20). */
    public function render_research_lessons_max_count_field() {
        $option = 'presshub_ai_research_lessons_max_count';
        $value  = PressHub_AI_Settings_Storage::get_research_lessons_max_count();
        ?>
        <input type="number" min="1" max="50" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Most accepted lessons considered for one Research Orchestrator call, newest updated first (1 to 50). Lessons over the limit are recorded as a cut and shown as not sent. Default: 20.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** #536 slice 4: character budget for accepted lessons sent to the Orchestrator (200-5000, default 2000). */
    public function render_research_lessons_max_chars_field() {
        $option = 'presshub_ai_research_lessons_max_chars';
        $value  = PressHub_AI_Settings_Storage::get_research_lessons_max_chars();
        ?>
        <input type="number" min="200" max="5000" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Character budget for accepted lessons sent to the Research Orchestrator (200 to 5,000). Lessons are included whole until the budget is reached; omitted lessons are recorded as a cut and shown as not sent. Default: 2,000.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_research_principles_review_chars_field() {
        $option = 'presshub_ai_research_principles_review_chars';
        $value  = PressHub_AI_Settings_Storage::get_research_principles_review_chars();
        ?>
        <input type="number" min="2000" max="30000" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Most characters of the article draft reviewed against the editorial principles (2,000 to 30,000). Longer drafts are cut for the review and the cut is recorded. Default: 12,000.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_text_status_field() {
        $option   = 'presshub_ai_briefing_text_status';
        $selected = (string) get_option( $option, 'pending' );
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>">
            <option value="pending" <?php echo 'pending' === $selected ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'Pending Review', 'presshub-ai-editor' ); ?></option>
            <option value="draft" <?php echo 'draft' === $selected ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'Draft', 'presshub-ai-editor' ); ?></option>
            <option value="publish" <?php echo 'publish' === $selected ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'Publish Immediately', 'presshub-ai-editor' ); ?></option>
        </select>
        <p class="description"><?php echo esc_html__( 'Default status for newly generated morning text briefing posts.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /**
     * Issue #65 — Settings-First: editor for the title prefix prepended to
     * the generated Text Story post title. The prefix is read via
     * PressHub_AI_Settings_Storage::get_briefing_text_title_prefix() in
     * PressHub_AI_News_Curator::compose_text_story_title().
     */
    public function render_briefing_text_title_prefix_field() {
        $option = 'presshub_ai_briefing_text_title_prefix';
        $value  = PressHub_AI_Settings_Storage::get_briefing_text_title_prefix();
        ?>
        <input type="text" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" maxlength="60" placeholder="<?php echo esc_attr__( 'e.g. Πρωινή Ενημέρωση:', 'presshub-ai-editor' ); ?>" />
        <!-- Issue #92 — translatable description strings must not contain raw HTML tags.
             The previous wording mentioned the curator's &lt;h1&gt; tag literally, which the
             browser parsed as a real heading and which then consumed the rest of the
             &lt;p&gt; paragraph (rendering "already contains it." as an oversized bold
             heading). The fix uses the safe inline-code form so the literal renders
             as documentation, not as a parsed element. -->
        <p class="description"><?php echo wp_kses( __( 'Editorial prefix prepended to the generated Text Story post title (e.g. "Πρωινή Ενημέρωση:"). Leave blank to use the curator\'s headline verbatim. Max 60 characters. Default: "Πρωινή Ενημέρωση:". A duplicate-prefix collision guard prevents the same prefix from appearing twice when the curator\'s <code>&lt;h1&gt;</code> headline already contains it.', 'presshub-ai-editor' ), [ 'code' => [] ] ); ?></p>
        <?php
    }

    /**
     * Issue #65 — Settings-First: editor for the date() format token
     * appended after the title prefix and headline. Empty string disables
     * the date suffix.
     */
    public function render_briefing_text_title_date_format_field() {
        $option = 'presshub_ai_briefing_text_title_date_format';
        $value  = PressHub_AI_Settings_Storage::get_briefing_text_title_date_format();
        ?>
        <input type="text" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="small-text" maxlength="30" placeholder="<?php echo esc_attr__( 'e.g. d/m/Y', 'presshub-ai-editor' ); ?>" />
        <p class="description"><?php echo esc_html__( 'date() format appended after the title prefix and headline (e.g. "d/m/Y" → 26/08/2026). Leave blank to omit the date. Default: "d/m/Y". Tokens are validated by PHP\'s date() function before being saved.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_noon_text_title_prefix_field() {
        $option = 'presshub_ai_briefing_noon_text_title_prefix';
        $value  = PressHub_AI_Settings_Storage::get_briefing_noon_text_title_prefix();
        ?>
        <input type="text" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" maxlength="60" placeholder="<?php echo esc_attr__( 'e.g. Μεσημβρινή Ενημέρωση:', 'presshub-ai-editor' ); ?>" />
        <p class="description"><?php echo esc_html__( 'Editorial prefix prepended to the generated Noon Text Story post title (e.g. "Μεσημβρινή Ενημέρωση:"). Leave blank to use the curator\'s headline verbatim. Max 60 characters. Default: "Μεσημβρινή Ενημέρωση:".', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_podcast_title_prefix_field() {
        $option = 'presshub_ai_briefing_podcast_title_prefix';
        $value  = PressHub_AI_Settings_Storage::get_briefing_podcast_title_prefix();
        ?>
        <input type="text" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" maxlength="60" placeholder="<?php echo esc_attr__( 'e.g. Πρωινό Podcast Ενημέρωσης - ', 'presshub-ai-editor' ); ?>" />
        <p class="description"><?php echo esc_html__( 'Editorial prefix prepended to the generated Morning Podcast post title (e.g. "Πρωινό Podcast Ενημέρωσης - "). Default: "Πρωινό Podcast Ενημέρωσης - ".', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_noon_podcast_title_prefix_field() {
        $option = 'presshub_ai_briefing_noon_podcast_title_prefix';
        $value  = PressHub_AI_Settings_Storage::get_briefing_noon_podcast_title_prefix();
        ?>
        <input type="text" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" maxlength="60" placeholder="<?php echo esc_attr__( 'e.g. Μεσημβρινό Podcast Ενημέρωσης - ', 'presshub-ai-editor' ); ?>" />
        <p class="description"><?php echo esc_html__( 'Editorial prefix prepended to the generated Noon Podcast post title (e.g. "Μεσημβρινό Podcast Ενημέρωσης - "). Default: "Μεσημβρινό Podcast Ενημέρωσης - ".', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /**
     * Render an interactive media library image pool manager.
     *
     * @param string $option        WordPress option name storing comma-separated attachment IDs.
     * @param string $edition_label Label for the edition (e.g. 'Morning', 'Noon').
     * @param string $description   Help text describing the pool.
     */
    public function render_image_pool_manager( string $option, string $edition_label, string $description ) {
        $raw_value  = (string) get_option( $option, '' );
        $is_noon    = 'presshub_ai_briefing_featured_image_ids_noon' === $option;

        $sanitized_csv = PressHub_AI_Settings_Storage::sanitize_briefing_featured_image_ids( $raw_value );
        $ids           = '' !== $sanitized_csv ? array_map( 'intval', explode( ',', $sanitized_csv ) ) : [];
        $has_images    = ! empty( $ids );
        ?>
        <div class="presshub-image-pool-manager" data-option="<?php echo esc_attr( $option ); ?>">
            <input type="hidden" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $sanitized_csv ); ?>" />

            <div class="presshub-image-pool-grid">
                <?php
                foreach ( $ids as $id ) :
                    $thumb_url = function_exists( 'wp_get_attachment_image_url' )
                        ? wp_get_attachment_image_url( $id, 'thumbnail' )
                        : false;
                    if ( ! $thumb_url && function_exists( 'wp_get_attachment_url' ) ) {
                        $thumb_url = wp_get_attachment_url( $id );
                    }
                    if ( ! $thumb_url ) {
                        $thumb_url = 'data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100" viewBox="0 0 100 100"><rect width="100" height="100" fill="%23eee"/><text x="50%" y="50%" dominant-baseline="middle" text-anchor="middle" fill="%23999" font-size="12">#' . esc_attr( $id ) . '</text></svg>';
                    }
                    ?>
                    <div class="presshub-image-pool-item" data-id="<?php echo esc_attr( $id ); ?>">
                        <img src="<?php echo esc_url( $thumb_url ); ?>" alt="<?php echo esc_attr( sprintf( /* translators: %d: ID. */ __( 'Image #%d', 'presshub-ai-editor' ), $id ) ); ?>" />
                        <span class="presshub-image-pool-badge">#<?php echo esc_html( $id ); ?></span>
                        <button type="button" class="presshub-image-pool-remove" title="<?php echo esc_attr__( 'Remove image from pool', 'presshub-ai-editor' ); ?>" aria-label="<?php echo esc_attr__( 'Remove image', 'presshub-ai-editor' ); ?>">&times;</button>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="presshub-image-pool-empty<?php echo $has_images ? ' presshub-is-hidden' : ''; ?>">
                <p class="description"><?php echo esc_html__( 'No images in pool. Click below to select images from the Media Library.', 'presshub-ai-editor' ); ?></p>
            </div>

            <?php if ( $is_noon ) : ?>
                <p class="presshub-image-pool-fallback description<?php echo $has_images ? ' presshub-is-hidden' : ''; ?>">
                    <em><?php echo esc_html__( 'Note: If the Noon pool is empty, PressHub AI automatically falls back to the Morning pool.', 'presshub-ai-editor' ); ?></em>
                </p>
            <?php endif; ?>

            <div class="ph-margin-top-10px presshub-image-pool-actions">
                <button type="button" class="button button-secondary presshub-select-pool-images-btn">
                    <span class="ph-vertical-align-middle ph-margin-right-4px dashicons dashicons-images-alt2"></span>
                    <?php echo esc_html__( 'Select Images from Media Library', 'presshub-ai-editor' ); ?>
                </button>
                <button type="button" class="ph-margin-left-10px button button-link-delete presshub-clear-pool-images-btn<?php echo ! $has_images ? ' presshub-is-hidden' : ''; ?>">
                    <?php echo esc_html__( 'Clear All', 'presshub-ai-editor' ); ?>
                </button>
            </div>

            <p class="ph-margin-top-6px description"><?php echo esc_html( $description ); ?></p>
        </div>
        <?php
    }

    public function render_briefing_featured_image_ids_morning_field() {
        $this->render_image_pool_manager(
            'presshub_ai_briefing_featured_image_ids_morning',
            __( 'Morning', 'presshub-ai-editor' ),
            __( 'Media Library images for Morning daily briefings and audio podcasts. PressHub AI will randomly cycle through this pool to assign featured images (post thumbnails).', 'presshub-ai-editor' )
        );
    }

    public function render_briefing_featured_image_ids_noon_field() {
        $this->render_image_pool_manager(
            'presshub_ai_briefing_featured_image_ids_noon',
            __( 'Noon', 'presshub-ai-editor' ),
            __( 'Media Library images for Noon updates. If empty, PressHub AI automatically falls back to the Morning pool.', 'presshub-ai-editor' )
        );
    }

    public function render_briefing_featured_image_source_field() {
        $option   = 'presshub_ai_briefing_featured_image_source';
        $selected = PressHub_AI_Settings_Storage::get_briefing_featured_image_source();
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" class="regular-text">
            <option value="pool" <?php selected( $selected, 'pool' ); ?>><?php echo esc_html__( 'Featured Image Pool (Random Selection with Collision Avoidance)', 'presshub-ai-editor' ); ?></option>
            <option value="auto_generate" <?php selected( $selected, 'auto_generate' ); ?>><?php echo esc_html__( 'Automatic AI Image Generation (analyzing article content)', 'presshub-ai-editor' ); ?></option>
        </select>
        <p class="description"><?php echo esc_html__( 'Choose whether text briefings pick an image randomly from the Featured Image Pool or automatically synthesize a custom editorial image using the configured AI image generator (with automatic fallback to the pool if generation fails).', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /**
     * A Featured Image Studio template select. A stored template that was
     * deleted shows as missing (Editorial photo is used for it).
     */
    private function render_image_template_select( string $option, string $selected, string $kind = '' ) {
        require_once __DIR__ . '/class-image-prompt-templates.php';
        $templates = PressHub_AI_Image_Prompt_Templates::get_all();
        $ids       = array_column( $templates, 'id' );
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" class="presshub-auto-images-select" data-default="<?php echo esc_attr( PressHub_AI_Settings_Storage::default_auto_image_template( $kind ) ); ?>">
            <?php if ( ! in_array( $selected, $ids, true ) ) : ?>
                <option value="<?php echo esc_attr( $selected ); ?>" selected="selected" data-missing="1"><?php echo esc_html( $this->missing_template_label( $kind ) ); ?></option>
            <?php endif; ?>
            <optgroup label="<?php echo esc_attr__( 'Built-in', 'presshub-ai-editor' ); ?>">
                <?php foreach ( $templates as $tpl ) : if ( empty( $tpl['builtin'] ) ) { continue; } ?>
                    <option value="<?php echo esc_attr( $tpl['id'] ); ?>" <?php selected( $selected, $tpl['id'] ); ?>><?php echo esc_html( $tpl['name'] ); ?></option>
                <?php endforeach; ?>
            </optgroup>
            <?php if ( count( $templates ) > count( PressHub_AI_Image_Prompt_Templates::get_builtin_templates() ) ) : ?>
                <optgroup data-group="saved" label="<?php echo esc_attr__( 'Saved templates', 'presshub-ai-editor' ); ?>">
                    <?php foreach ( $templates as $tpl ) : if ( ! empty( $tpl['builtin'] ) ) { continue; } ?>
                        <option value="<?php echo esc_attr( $tpl['id'] ); ?>" <?php selected( $selected, $tpl['id'] ); ?>><?php echo esc_html( $tpl['name'] ); ?></option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endif; ?>
        </select>
        <?php
    }

    /** A stored template that was deleted: names the template used instead (the kind's default). */
    private function missing_template_label( string $kind ): string {
        if ( 'light_story' === $kind ) {
            return __( 'Missing template (Editorial illustration is used)', 'presshub-ai-editor' );
        }
        return 'social_trending' === $kind
            ? __( 'Missing template (Editorial cartoon is used)', 'presshub-ai-editor' )
            : __( 'Missing template (Editorial photo is used)', 'presshub-ai-editor' );
    }

    /**
     * The automatic post types, their labels and where their image source is
     * set: kind => [ label, source text, makes an AI image, link, link label, source field id ].
     * With Generate featured images off, a post set to AI says so and names what it gets instead.
     */
    private function auto_image_rows( ?bool $enabled = null ): array {
        $enabled    = null === $enabled ? PressHub_AI_Settings_Storage::get_image_feature_enabled() : $enabled;
        $text_ai    = 'auto_generate' === PressHub_AI_Settings_Storage::get_briefing_featured_image_source();
        $podcast_ai = 'auto_generate' === PressHub_AI_Settings_Storage::get_briefing_podcast_featured_image_source();
        $trend_ai   = 'auto_generate' === PressHub_AI_Settings_Storage::get_social_trending_image_source();
        $ai         = __( 'AI image with this template', 'presshub-ai-editor' );
        $pool       = __( 'Featured Image Pool, so no AI image is made', 'presshub-ai-editor' );
        $pool_off   = __( 'Featured Image Pool: AI is chosen, but Generate featured images is off', 'presshub-ai-editor' );
        $top        = __( 'Top post\'s picture, so no AI image is made', 'presshub-ai-editor' );
        $top_off    = __( 'Top post\'s picture: AI is chosen, but Generate featured images is off', 'presshub-ai-editor' );
        $in_brief   = __( 'Change in Daily Briefing', 'presshub-ai-editor' );
        $source     = static function ( bool $chosen, string $none, string $off ) use ( $enabled, $ai ): array {
            if ( ! $chosen ) {
                return [ $none, false ];
            }
            return $enabled ? [ $ai, true ] : [ $off, false ];
        };
        $rows   = [];
        $labels = [
            'briefing_morning' => __( 'Morning briefing', 'presshub-ai-editor' ),
            'briefing_noon'    => __( 'Noon briefing', 'presshub-ai-editor' ),
            'podcast_morning'  => __( 'Morning podcast', 'presshub-ai-editor' ),
            'podcast_noon'     => __( 'Noon podcast', 'presshub-ai-editor' ),
            'social_trending'  => __( 'Trending in Cyprus', 'presshub-ai-editor' ),
            'light_story'      => __( 'Daily light story', 'presshub-ai-editor' ),
            'research_article' => __( 'Research articles', 'presshub-ai-editor' ),
        ];
        foreach ( [ 'briefing_morning', 'briefing_noon' ] as $kind ) {
            $rows[ $kind ] = array_merge( [ $labels[ $kind ] ], $source( $text_ai, $pool, $pool_off ), [ PressHub_Settings_Sections::url( 'daily-briefing', 'presshub_ai_briefing_featured_image_source' ), $in_brief, 'presshub_ai_briefing_featured_image_source' ] );
        }
        foreach ( [ 'podcast_morning', 'podcast_noon' ] as $kind ) {
            $rows[ $kind ] = array_merge( [ $labels[ $kind ] ], $source( $podcast_ai, $pool, $pool_off ), [ PressHub_Settings_Sections::url( 'daily-briefing', 'presshub_ai_briefing_podcast_featured_image_source' ), $in_brief, 'presshub_ai_briefing_podcast_featured_image_source' ] );
        }
        $rows['social_trending'] = array_merge( [ $labels['social_trending'] ], $source( $trend_ai, $top, $top_off ), [ PressHub_Settings_Sections::url( 'social-listening', 'presshub_ai_social_trending_image_source' ), __( 'Change in Social listening', 'presshub-ai-editor' ), 'presshub_ai_social_trending_image_source' ] );
        // The light story always makes an AI image when the feature is on, and none otherwise.
        $light_on = class_exists( 'PressHub_Social_Settings_Storage' ) && PressHub_Social_Settings_Storage::get_light_story_enabled();
        $rows['light_story'] = [
            $labels['light_story'],
            $enabled ? $ai : __( 'No featured image: Generate featured images is off', 'presshub-ai-editor' ),
            $enabled,
            PressHub_Settings_Sections::url( 'social-publishing', 'presshub_social_light_story_enabled' ),
            $light_on ? __( 'On in Social publishing', 'presshub-ai-editor' ) : __( 'Off: turn on in Social publishing', 'presshub-ai-editor' ),
            'presshub_social_light_story_enabled',
        ];
        // #439: research articles always use the automatic image flow when Generate featured images is on.
        $rows['research_article'] = [
            $labels['research_article'],
            $enabled ? $ai : __( 'No featured image: Generate featured images is off', 'presshub-ai-editor' ),
            $enabled,
            PressHub_Settings_Sections::url( 'daily-briefing', 'briefing-research' ),
            __( 'Change in Daily Briefing → Research articles', 'presshub-ai-editor' ),
            'presshub_ai_research_articles_enabled',
        ];
        return $rows;
    }

    /**
     * Writing & QA → Featured images: one row per automatic post type with
     * the prompt template its AI image uses (the home of these six settings).
     */
    public function render_auto_images_table() {
        $enabled = PressHub_AI_Settings_Storage::get_image_feature_enabled();
        $rows    = $this->auto_image_rows( $enabled );
        $options = PressHub_AI_Settings_Storage::auto_image_template_options();
        ?>
        <div class="presshub-auto-images" role="group" aria-labelledby="presshub-auto-images-heading">
            <p class="description"><?php echo esc_html__( 'The prompt template each automatic post uses when it makes its own AI featured image. Trending in Cyprus defaults to Editorial cartoon, so a picture drawn from social posts is not taken for a news photo.', 'presshub-ai-editor' ); ?></p>
            <?php if ( ! $enabled ) : ?>
                <p class="presshub-auto-images-off"><strong><?php echo esc_html__( 'Note:', 'presshub-ai-editor' ); ?></strong> <?php echo esc_html__( 'Generate featured images is off above, so no automatic post makes an AI image until you turn it on.', 'presshub-ai-editor' ); ?></p>
            <?php endif; ?>
            <table class="widefat striped presshub-auto-images-table">
                <caption class="screen-reader-text"><?php echo esc_html__( 'Prompt template for each automatic post', 'presshub-ai-editor' ); ?></caption>
                <thead>
                    <tr>
                        <th scope="col"><?php echo esc_html__( 'Post', 'presshub-ai-editor' ); ?></th>
                        <th scope="col"><?php echo esc_html__( 'Prompt template', 'presshub-ai-editor' ); ?></th>
                        <th scope="col"><?php echo esc_html__( 'Featured image now', 'presshub-ai-editor' ); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( $rows as $kind => $row ) : $option = $options[ $kind ]; ?>
                        <tr>
                            <th scope="row"><label for="<?php echo esc_attr( $option ); ?>"><?php echo esc_html( $row[0] ); ?></label></th>
                            <td><?php $this->render_image_template_select( $option, PressHub_AI_Settings_Storage::get_auto_image_template( $kind ), $kind ); ?></td>
                            <td class="presshub-auto-images-source<?php echo $row[2] ? ' is-ai' : ''; ?>">
                                <?php echo esc_html( $row[1] ); ?>.
                                <?php /* translators: 1: where to change it, 2: automatic post, e.g. Noon podcast. */ ?>
                                <a href="<?php echo esc_url( $row[3] ); ?>" aria-label="<?php echo esc_attr( sprintf( __( '%1$s: image source for %2$s', 'presshub-ai-editor' ), $row[4], $row[0] ) ); ?>"><?php echo esc_html( $row[4] ); ?></a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    /**
     * Read-only line naming the templates of some automatic post types, with
     * a link to their home in Writing & QA (rule 1.3).
     */
    private function auto_image_templates_line( array $kinds, string $note = '', string $lead = '' ): string {
        require_once __DIR__ . '/class-image-prompt-templates.php';
        $rows  = $this->auto_image_rows();
        $parts = [];
        foreach ( $kinds as $kind ) {
            // get(), not resolve(): only showing it, so no missing-template warning in the log.
            $found   = PressHub_AI_Image_Prompt_Templates::get( PressHub_AI_Settings_Storage::get_auto_image_template( $kind ) );
            $name    = $found ? $found['name'] : $this->missing_template_label( $kind );
            // One kind after a lead-in ("Prompt template:") needs no row label.
            $parts[] = ( 1 === count( $kinds ) && '' !== $lead ) ? $name : sprintf( '%s: %s', $rows[ $kind ][0], $name );
        }
        return '<p class="presshub-model-line">' . ( '' !== $lead ? esc_html( $lead ) . ' ' : '' ) . esc_html( implode( ' · ', $parts ) ) . '. <a href="' . esc_url( PressHub_Settings_Sections::url( 'writing-qa', 'presshub-auto-images-heading' ) ) . '">' . esc_html__( 'Change in Writing & QA → Featured images → Automatic images', 'presshub-ai-editor' ) . '</a></p>'
            . ( '' !== $note ? '<p class="description">' . esc_html( $note ) . '</p>' : '' );
    }

    public function render_briefing_podcast_featured_image_source_field() {
        $option   = 'presshub_ai_briefing_podcast_featured_image_source';
        $selected = PressHub_AI_Settings_Storage::get_briefing_podcast_featured_image_source();
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" class="regular-text">
            <option value="pool" <?php selected( $selected, 'pool' ); ?>><?php echo esc_html__( 'Featured Image Pool (Random Selection with Collision Avoidance)', 'presshub-ai-editor' ); ?></option>
            <option value="auto_generate" <?php selected( $selected, 'auto_generate' ); ?>><?php echo esc_html__( 'Automatic AI Image Generation (analyzing podcast transcript)', 'presshub-ai-editor' ); ?></option>
        </select>
        <p class="description"><?php echo esc_html__( 'Choose whether audio podcast posts pick an image randomly from the Featured Image Pool or automatically synthesize a custom editorial image using the configured AI image generator (with automatic fallback to the pool if generation fails).', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_image_feature_enabled_field() {
        $option  = 'presshub_ai_image_feature_enabled';
        $checked = PressHub_AI_Settings_Storage::get_image_feature_enabled();
        ?>
        <label>
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="1" <?php checked( $checked, true ); ?> />
            <?php echo esc_html__( 'Turn on the AI Featured Image Studio in the post editor and the AI images of the automatic posts (Daily Briefing, podcasts and Trending in Cyprus).', 'presshub-ai-editor' ); ?>
        </label>
        <?php
    }

    public function render_image_aspect_ratio_field() {
        $option   = 'presshub_ai_image_aspect_ratio';
        $selected = PressHub_AI_Settings_Storage::get_image_aspect_ratio();
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" class="regular-text">
            <option value="16:9" <?php selected( $selected, '16:9' ); ?>><?php echo esc_html__( '16:9 Landscape (Recommended for News Featured Images)', 'presshub-ai-editor' ); ?></option>
            <option value="1:1" <?php selected( $selected, '1:1' ); ?>><?php echo esc_html__( '1:1 Square (1024x1024)', 'presshub-ai-editor' ); ?></option>
            <option value="4:3" <?php selected( $selected, '4:3' ); ?>><?php echo esc_html__( '4:3 Standard', 'presshub-ai-editor' ); ?></option>
        </select>
        <p class="description"><?php echo esc_html__( 'Target aspect ratio for synthesized featured images.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_image_analysis_prompt_field() {
        $option = 'presshub_ai_image_analysis_prompt';
        $value  = PressHub_AI_Settings_Storage::get_image_analysis_prompt();
        ?>
        <textarea name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" rows="14" class="ph-font-family-monospace ph-font-size-13px ph-line-height-1_5 large-text code"><?php echo esc_textarea( $value ); ?></textarea>
        <p class="description"><?php echo esc_html__( 'The instructions of the built-in Editorial photo (default) template: the AI follows them to write the image prompt from the article. Available placeholders: {title}, {content}. Leave empty to restore plugin default template. Saved with Save settings.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /**
     * Featured Image Studio prompt templates: a structured store with its own
     * editor (settings design rule 2.7). Changes save at once through the
     * template endpoints, not with the section's Save. The fields here carry
     * no name, so the section form never posts them.
     */
    public function render_image_prompt_templates_manager() {
        require_once __DIR__ . '/class-image-prompt-templates.php';
        $payload = PressHub_AI_Image_Prompt_Templates::client_payload();
        ?>
        <div id="presshub-image-templates-manager" class="presshub-image-templates-manager" role="group" aria-labelledby="presshub-image-templates-heading" data-templates="<?php echo esc_attr( wp_json_encode( $payload ) ); ?>">
            <p class="description"><?php echo esc_html__( 'The templates editors pick in the Featured Image Studio of the post editor, and that the automatic posts in Automatic images above use. A template is the instructions the AI follows when it writes the image prompt from the article. Changes here are saved at once, without Save settings.', 'presshub-ai-editor' ); ?></p>
            <table class="widefat striped presshub-image-templates-table">
                <caption class="screen-reader-text"><?php echo esc_html__( 'Featured Image Studio prompt templates', 'presshub-ai-editor' ); ?></caption>
                <thead>
                    <tr>
                        <th scope="col"><?php echo esc_html__( 'Template', 'presshub-ai-editor' ); ?></th>
                        <th scope="col"><?php echo esc_html__( 'Kind', 'presshub-ai-editor' ); ?></th>
                        <th scope="col"><?php echo esc_html__( 'Actions', 'presshub-ai-editor' ); ?></th>
                    </tr>
                </thead>
                <tbody id="presshub-image-templates-rows">
                    <?php foreach ( $payload as $tpl ) : ?>
                        <tr data-template-id="<?php echo esc_attr( $tpl['id'] ); ?>">
                            <th scope="row" class="presshub-image-templates-name"><strong><?php echo esc_html( $tpl['name'] ); ?></strong></th>
                            <td class="presshub-image-templates-kind"><?php echo esc_html( $tpl['builtin'] ? __( 'Built-in', 'presshub-ai-editor' ) : __( 'Saved', 'presshub-ai-editor' ) ); ?></td>
                            <td class="presshub-image-templates-actions"></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p class="presshub-image-templates-add-row">
                <button type="button" class="button" id="presshub-image-templates-add"><?php echo esc_html__( 'Add template', 'presshub-ai-editor' ); ?></button>
            </p>
            <div id="presshub-image-templates-editor" class="presshub-image-templates-editor" role="group" aria-labelledby="presshub-image-templates-editor-title" hidden>
                <h4 id="presshub-image-templates-editor-title" class="presshub-image-templates-editor-title" tabindex="-1"></h4>
                <p class="presshub-image-templates-field">
                    <label for="presshub-image-templates-name"><?php echo esc_html__( 'Name', 'presshub-ai-editor' ); ?></label>
                    <input type="text" id="presshub-image-templates-name" class="regular-text presshub-no-dirty" maxlength="<?php echo esc_attr( (string) PressHub_AI_Image_Prompt_Templates::MAX_NAME_LEN ); ?>" autocomplete="off" />
                </p>
                <p class="presshub-image-templates-field">
                    <label for="presshub-image-templates-text"><?php echo esc_html__( 'Instructions', 'presshub-ai-editor' ); ?></label>
                    <textarea id="presshub-image-templates-text" class="large-text code presshub-no-dirty" rows="12" maxlength="<?php echo esc_attr( (string) PressHub_AI_Image_Prompt_Templates::MAX_TEMPLATE_LEN ); ?>" aria-describedby="presshub-image-templates-text-help"></textarea>
                    <span id="presshub-image-templates-text-help" class="description"><?php echo __( '<code>{title}</code> and <code>{content}</code> are replaced with the article. Without <code>{content}</code> the article is added at the end.', 'presshub-ai-editor' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- translatable string with inline code tags only. ?></span>
                </p>
                <p class="presshub-image-templates-editor-actions">
                    <button type="button" class="button button-primary" id="presshub-image-templates-save"><?php echo esc_html__( 'Save template', 'presshub-ai-editor' ); ?></button>
                    <button type="button" class="button" id="presshub-image-templates-copy" hidden><?php echo esc_html__( 'Copy into a new template', 'presshub-ai-editor' ); ?></button>
                    <button type="button" class="button-link" id="presshub-image-templates-cancel"><?php echo esc_html__( 'Close', 'presshub-ai-editor' ); ?></button>
                </p>
            </div>
            <p id="presshub-image-templates-status" class="presshub-image-templates-status" role="status" aria-live="polite"></p>
        </div>
        <?php
    }

    public function render_image_metadata_enabled_field() {
        $option  = 'presshub_ai_image_metadata_enabled';
        $enabled = PressHub_AI_Settings_Storage::get_image_metadata_enabled();
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
        <label for="presshub_ai_image_metadata_enabled">
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="presshub_ai_image_metadata_enabled" value="1" <?php checked( true, $enabled ); ?> />
            <?php echo esc_html__( 'Write descriptive Title, Alternative Text, Caption and Description for every AI-generated image.', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description"><?php echo esc_html__( 'Default: Enabled. Uses the Article Analysis AI Provider to describe the image in the article\'s language and gives the file a descriptive name, so images are easy to find and reuse in the Media Library.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_seo_auto_enabled_field() {
        $option  = 'presshub_ai_seo_auto_enabled';
        $enabled = PressHub_AI_Settings_Storage::get_seo_auto_enabled();
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
        <label for="presshub_ai_seo_auto_enabled">
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="presshub_ai_seo_auto_enabled" value="1" <?php checked( true, $enabled ); ?> />
            <?php echo esc_html__( 'Automatically fill tags, meta description and focus keyphrase for Daily Briefing posts, podcasts and AI Co-Author drafts.', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description"><?php echo esc_html__( 'Default: Enabled. Briefing and podcast posts get tags and an SEO excerpt when they are created. For co-author drafts the tags and excerpt are added to the editor when you insert the draft, so you can still review them before saving.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_seo_enhance_enabled_field() {
        $option  = 'presshub_ai_briefing_seo_enhance_enabled';
        $enabled = PressHub_AI_Settings_Storage::get_briefing_seo_enhance_enabled();
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
        <label for="presshub_ai_briefing_seo_enhance_enabled">
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="presshub_ai_briefing_seo_enhance_enabled" value="1" <?php checked( true, $enabled ); ?> />
            <?php echo esc_html__( 'Shape Daily Briefing posts for search: a title of at most 65 characters, short paragraphs, links to the source articles, and links to related earlier posts.', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description"><?php echo esc_html__( 'Default: Enabled. Source links that do not match a harvested article are removed, a "Πηγές" list is added, the first mention of each tag links to its tag page, and a "Διαβάστε επίσης" list links up to 4 related posts.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_seo_max_tags_field() {
        $option = 'presshub_ai_seo_max_tags';
        $value  = PressHub_AI_Settings_Storage::get_seo_max_tags();
        ?>
        <input type="number" min="1" max="15" step="1" name="<?php echo esc_attr( $option ); ?>" id="presshub_ai_seo_max_tags" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Upper limit of tags assigned to a post automatically (1 - 15). Default 8. Existing site tags are reused where they fit.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_seo_review_enabled_field() {
        $option  = 'presshub_ai_seo_review_enabled';
        $enabled = PressHub_AI_Settings_Storage::get_seo_review_enabled();
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
        <label for="presshub_ai_seo_review_enabled">
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="presshub_ai_seo_review_enabled" value="1" <?php checked( true, $enabled ); ?> />
            <?php echo esc_html__( 'Score SEO in the QA review and act on a low score.', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description"><?php echo esc_html__( 'Default: Enabled. Scores headline, excerpt, tags, category, images and alt text, structure and links in the QA review, and alerts the editor (or holds the post) when the score is below the minimum.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_podcast_include_text_field() {
        $option  = 'presshub_ai_briefing_podcast_include_text';
        $checked = PressHub_AI_Settings_Storage::get_briefing_podcast_include_text();
        ?>
        <label>
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="1" <?php checked( $checked, true ); ?> />
            <?php echo esc_html__( 'Include full dialogue text in podcast post content (Default: Disabled, audio player only with dialogue managed via the Podcast Editor metabox).', 'presshub-ai-editor' ); ?>
        </label>
        <?php
    }

    public function render_briefing_podcast_status_field() {
        $option   = 'presshub_ai_briefing_podcast_status';
        $selected = (string) get_option( $option, 'pending' );
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>">
            <option value="pending" <?php echo 'pending' === $selected ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'Pending Review', 'presshub-ai-editor' ); ?></option>
            <option value="draft" <?php echo 'draft' === $selected ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'Draft', 'presshub-ai-editor' ); ?></option>
            <option value="publish" <?php echo 'publish' === $selected ? 'selected="selected"' : ''; ?>><?php echo esc_html__( 'Publish Immediately', 'presshub-ai-editor' ); ?></option>
        </select>
        <p class="description"><?php echo esc_html__( 'Default status for newly generated podcast posts.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_briefing_text_prompt_field() {
        $option  = 'presshub_ai_briefing_text_prompt';
        $default = class_exists( 'PressHub_AI_News_Curator' )
            ? ( new PressHub_AI_News_Curator() )->get_default_curation_prompt()
            : '';
        $value   = (string) get_option( $option, '' );
        ?>
        <textarea name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" rows="6" class="large-text code" placeholder="<?php echo esc_attr( __( 'Leave empty to use standard Greek editorial curation prompt...', 'presshub-ai-editor' ) ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
        <p>
            <button type="button" class="button button-secondary presshub-reset-prompt" data-target="<?php echo esc_attr( $option ); ?>" data-default="">
                <?php echo esc_html__( 'Clear / Reset Custom Prompt', 'presshub-ai-editor' ); ?>
            </button>
            <button type="button" class="button button-secondary presshub-show-default-prompt" data-target="<?php echo esc_attr( $option ); ?>" data-default="<?php echo esc_attr( $default ); ?>">
                <?php echo esc_html__( 'Load Default Template for Editing', 'presshub-ai-editor' ); ?>
            </button>
        </p>
        <p class="description"><?php echo esc_html__( 'Custom system prompt for Greek text story curation. Leave empty to use standard prompt. Supports placeholders: {date}, {sources_list}, {articles_count}. (Optional: {articles_context} if you prefer articles placed inside the system prompt rather than the user prompt).', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /**
     * Issue #90 — Render the podcast dialogue style selector.
     */
    public function render_briefing_podcast_style_field() {
        $option = 'presshub_ai_briefing_podcast_style';
        $value  = PressHub_AI_Settings_Storage::get_podcast_style();
        $styles = [
            'default_greek_chat'             => __( 'Default Greek Chat (NotebookLM-style, conversational)', 'presshub-ai-editor' ),
            'bbc_broadcasting_standards'     => __( 'BBC Broadcasting Standards (formal, neutral, third-person)', 'presshub-ai-editor' ),
            'conversational_news_reporting'  => __( 'Conversational News Reporting (informal, first-person, opinionated)', 'presshub-ai-editor' ),
        ];
        ?>
        <select name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" class="regular-text">
            <?php foreach ( $styles as $key => $label ) : ?>
                <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $value, $key ); ?>>
                    <?php echo esc_html( $label ); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <p class="description"><?php
            echo esc_html__( 'Selects the dialogue style template that the podcast producer will use. The per-style override textareas below let you customize each style\'s prompts (3 hosts × 3 styles = 9 override fields).', 'presshub-ai-editor' );
        ?></p>
        <?php
    }

    /**
     * Issue #108 — Section 3: Podcast Dialogue Styles & Prompt Studio
     * Tabbed Prompt Studio with primary Style Tabs, Presenter Subtabs, pre-filled textareas,
     * template load/clear actions, and empty prompt warning states.
     */
    public function render_briefing_prompt_studio() {
        $styles = [
            'default_greek_chat'             => __( 'Default Greek Chat', 'presshub-ai-editor' ),
            'bbc_broadcasting_standards'     => __( 'BBC Broadcasting Standards', 'presshub-ai-editor' ),
            'conversational_news_reporting' => __( 'Conversational News Reporting', 'presshub-ai-editor' ),
        ];
        ?>
        <div class="ph-margin-top-15px ph-margin-bottom-15px presshub-prompt-style-tabs nav-tab-wrapper">
            <a href="#presshub-style-default_greek_chat" class="nav-tab presshub-style-tab nav-tab-active" data-style="default_greek_chat"><?php echo esc_html__( 'Default Greek Chat', 'presshub-ai-editor' ); ?></a>
            <a href="#presshub-style-bbc_broadcasting_standards" class="nav-tab presshub-style-tab" data-style="bbc_broadcasting_standards"><?php echo esc_html__( 'BBC Broadcasting Standards', 'presshub-ai-editor' ); ?></a>
            <a href="#presshub-style-conversational_news_reporting" class="nav-tab presshub-style-tab" data-style="conversational_news_reporting"><?php echo esc_html__( 'Conversational News Reporting', 'presshub-ai-editor' ); ?></a>
        </div>

        <?php foreach ( $styles as $style_key => $style_title ) : ?>
            <div id="presshub-style-<?php echo esc_attr( $style_key ); ?>" class="presshub-style-pane<?php echo ( 'default_greek_chat' === $style_key ) ? '' : ' presshub-is-hidden'; ?>">
                <div class="ph-display-flex ph-gap-8px ph-margin-bottom-12px presshub-prompt-host-tabs">
                    <button type="button" class="button button-primary presshub-host-tab" data-target="presshub-pane-<?php echo esc_attr( $style_key ); ?>-1"><?php echo esc_html__( '1 Presenter (Solo)', 'presshub-ai-editor' ); ?></button>
                    <button type="button" class="button button-secondary presshub-host-tab" data-target="presshub-pane-<?php echo esc_attr( $style_key ); ?>-2"><?php echo esc_html__( '2 Presenters (Duo)', 'presshub-ai-editor' ); ?></button>
                    <button type="button" class="button button-secondary presshub-host-tab" data-target="presshub-pane-<?php echo esc_attr( $style_key ); ?>-3"><?php echo esc_html__( '3 Presenters (Panel)', 'presshub-ai-editor' ); ?></button>
                </div>

                <?php
                foreach ( [ 1, 2, 3 ] as $host_count_n ) :
                    $option  = 'presshub_ai_briefing_podcast_prompt_' . $host_count_n . '_' . $style_key;
                    $val     = get_option( $option, null );
                    $default = class_exists( 'PressHub_AI_Podcast_Producer' ) ? PressHub_AI_Podcast_Producer::get_default_dialogue_prompt( $host_count_n, $style_key ) : '';
                    if ( null === $val || ( is_string( $val ) && str_starts_with( trim( $val ), 'You are' ) ) ) {
                        $val = $default;
                        update_option( $option, $val );
                    }
                    $val_str = (string) $val;
                    ?>
                    <div id="presshub-pane-<?php echo esc_attr( $style_key ); ?>-<?php echo absint( $host_count_n ); ?>" class="presshub-host-pane<?php echo ( 1 === $host_count_n ) ? '' : ' presshub-is-hidden'; ?>">
                        <textarea name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" rows="10" class="large-text code presshub-prompt-textarea"><?php echo esc_textarea( $val_str ); ?></textarea>

                        <p class="ph-margin-top-8px">
                            <button type="button" class="button button-secondary presshub-show-default-prompt" data-target="<?php echo esc_attr( $option ); ?>" data-default="<?php echo esc_attr( $default ); ?>">
                                <?php echo esc_html__( 'Load Built-in Template for Editing', 'presshub-ai-editor' ); ?>
                            </button>
                            <button type="button" class="button button-secondary presshub-reset-prompt" data-target="<?php echo esc_attr( $option ); ?>" data-default="">
                                <?php echo esc_html__( 'Clear Prompt', 'presshub-ai-editor' ); ?>
                            </button>
                        </p>

                        <div class="ph-margin-top-8px presshub-empty-prompt-warning notice notice-warning inline<?php echo empty( trim( $val_str ) ) ? '' : ' presshub-is-hidden'; ?>">
                            <p>⚠️ <strong><?php echo esc_html__( 'Warning:', 'presshub-ai-editor' ); ?></strong> <?php echo esc_html__( 'This prompt is currently empty. Dialogue generation for this style and presenter count will fail with an error unless a prompt is saved.', 'presshub-ai-editor' ); ?></p>
                        </div>

                        <p class="ph-margin-top-8px description">
                            <?php
                            if ( 1 === $host_count_n ) {
                                echo esc_html__( 'Available placeholders: {date}, {sources_list}, {articles_context}, {duration_text}, {word_budget}. Speaker label: [SPEAKER_1]:', 'presshub-ai-editor' );
                            } elseif ( 2 === $host_count_n ) {
                                echo esc_html__( 'Available placeholders: {date}, {sources_list}, {articles_context}, {duration_text}, {word_budget}. Speaker labels: [SPEAKER_1]:, [SPEAKER_2]:', 'presshub-ai-editor' );
                            } else {
                                echo esc_html__( 'Available placeholders: {date}, {sources_list}, {articles_context}, {duration_text}, {word_budget}. Speaker labels: [SPEAKER_1]:, [SPEAKER_2]:, [SPEAKER_3]:', 'presshub-ai-editor' );
                            }
                            ?>
                        </p>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
        <?php
    }

    /**
     * Render the QA Enabled checkbox.
     */
    public function render_qa_enabled_field() {
        $option  = 'presshub_ai_qa_enabled';
        $enabled = PressHub_AI_Settings_Storage::get_qa_enabled();
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
        <label for="presshub_ai_qa_enabled">
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="presshub_ai_qa_enabled" value="1" <?php checked( true, $enabled ); ?> />
            <?php echo esc_html__( 'Enable automated pre-publication AI editorial QA review gate.', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description">
            <?php echo esc_html__( 'When enabled, articles submitted for publication by authors or automated pipelines are scored before publishing. If the article fails to meet the minimum score, publication is blocked and reverted to Pending Review.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    /**
     * Render the Include Daily Briefings in QA review checkbox.
     */
    public function render_qa_include_briefings_field() {
        $option  = 'presshub_ai_qa_include_briefings';
        $enabled = PressHub_AI_Settings_Storage::get_qa_include_briefings();
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
        <label for="presshub_ai_qa_include_briefings">
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="presshub_ai_qa_include_briefings" value="1" <?php checked( true, $enabled ); ?> />
            <?php echo esc_html__( 'Subject automated Daily Briefing posts to AI QA evaluation before publishing.', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description">
            <?php echo esc_html__( 'Default: Enabled. When enabled, even if the briefing post status is set to "Publish immediately", it will only publish if it passes the QA review standard; otherwise it is held in Pending Review for editor inspection.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    /** Render "Check posts editors publish". */
    public function render_qa_check_editors_field() {
        $option = 'presshub_ai_qa_check_editors';
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
        <label for="presshub_ai_qa_check_editors">
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="presshub_ai_qa_check_editors" value="1" <?php checked( true, PressHub_AI_Settings_Storage::get_qa_check_editors() ); ?> />
            <?php echo esc_html__( 'Check posts that editors and admins publish or schedule.', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description"><?php echo esc_html__( 'Default: Enabled. Posts that editors and admins publish or schedule go through the QA gate too. A held post can be released with "Publish anyway" on PressHub → QA reviews, which records who released it and why.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** Render "Include Daily Briefing podcasts". */
    public function render_qa_include_podcasts_field() {
        $option = 'presshub_ai_qa_include_podcasts';
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
        <label for="presshub_ai_qa_include_podcasts">
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="presshub_ai_qa_include_podcasts" value="1" <?php checked( true, PressHub_AI_Settings_Storage::get_qa_include_podcasts() ); ?> />
            <?php echo esc_html__( 'Check Daily Briefing podcast posts before they publish.', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description"><?php echo esc_html__( 'Default: Enabled. The podcast script and show notes get the editorial and legal checks and the post gets the measured SEO checks before the configured podcast status applies.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** Render "Include the Trending roundup". */
    public function render_qa_include_trending_field() {
        $option = 'presshub_ai_qa_include_trending';
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
        <label for="presshub_ai_qa_include_trending">
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="presshub_ai_qa_include_trending" value="1" <?php checked( true, PressHub_AI_Settings_Storage::get_qa_include_trending() ); ?> />
            <?php echo esc_html__( 'Check the Trending in Cyprus roundup before it publishes.', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description"><?php echo esc_html__( 'Default: Enabled. The Trending in Cyprus summary and quoted posts get the legal check and the measured SEO checks; there is no editorial score for the roundup.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /**
     * Render the QA Minimum Passing Score input.
     */
    public function render_qa_min_score_field() {
        $option = 'presshub_ai_qa_min_score';
        $value  = PressHub_AI_Settings_Storage::get_qa_min_score();
        ?>
        <input type="number" min="50" max="100" step="1" name="<?php echo esc_attr( $option ); ?>" id="presshub_ai_qa_min_score" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
        <span class="description"><?php echo esc_html__( '/ 100', 'presshub-ai-editor' ); ?></span>
        <p class="description">
            <?php echo esc_html__( 'Minimum editorial score (50-100) required for publication. Articles scoring below this threshold are held in Pending Review. Default: 80.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    /** Render "Maximum gate release attempts". */
    public function render_gate_release_sweep_max_attempts_field() {
        $option = 'presshub_ai_gate_release_sweep_max_attempts';
        $value  = PressHub_AI_Settings_Storage::get_gate_release_sweep_max_attempts();
        ?>
        <input type="number" min="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::GATE_RELEASE_SWEEP_MAX_ATTEMPTS_MIN ); ?>" max="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::GATE_RELEASE_SWEEP_MAX_ATTEMPTS_MAX ); ?>" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'How many times the QA gate release sweep tries a Daily Briefing or podcast post whose release did not finish (1 - 10). Default: 3. After the last attempt the post stays in Pending Review, appears under Held by QA and the editor is alerted.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** Render "Wait between gate release attempts". */
    public function render_gate_release_sweep_backoff_min_field() {
        $option = 'presshub_ai_gate_release_sweep_backoff_min';
        $value  = PressHub_AI_Settings_Storage::get_gate_release_sweep_backoff_min();
        ?>
        <input type="number" min="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::GATE_RELEASE_SWEEP_BACKOFF_MIN_MIN ); ?>" max="<?php echo esc_attr( (string) PressHub_AI_Settings_Storage::GATE_RELEASE_SWEEP_BACKOFF_MIN_MAX ); ?>" step="1" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Minutes to wait after a failed gate release before the sweep tries again (1 - 120). Each retry waits twice as long (for example 15, then 30 minutes). Default: 15.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** Select of fixed choices, showing what is stored. */
    private function render_choice_select( string $option, string $selected, array $choices ): void {
        echo '<select name="' . esc_attr( $option ) . '" id="' . esc_attr( $option ) . '">';
        foreach ( $choices as $value => $label ) {
            echo '<option value="' . esc_attr( $value ) . '"' . ( $value === $selected ? ' selected="selected"' : '' ) . '>' . esc_html( $label ) . '</option>';
        }
        echo '</select>';
    }

    /** Render "When the legal check fails". */
    public function render_qa_legal_action_field() {
        $this->render_choice_select( 'presshub_ai_qa_legal_action', PressHub_AI_Settings_Storage::get_qa_legal_action(), [
            'alert' => __( 'Alert only: publish and email all editors', 'presshub-ai-editor' ),
            'hold'  => __( 'Hold in Pending Review and email all editors', 'presshub-ai-editor' ),
            'off'   => __( 'Off: skip the legal check', 'presshub-ai-editor' ),
        ] );
        ?>
        <p class="description"><?php echo esc_html__( 'Default: Alert only. The legal check looks for defamation, unattributed allegations, privacy and personal data, minors and victims, hate speech and copied material. Alert only publishes and sends a legal warning to all editors; Hold keeps the post in Pending Review and also sends the legal warning to all editors; Off skips the check.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** Render "Legal risk that fails the check". */
    public function render_qa_legal_fail_risk_field() {
        $this->render_choice_select( 'presshub_ai_qa_legal_fail_risk', PressHub_AI_Settings_Storage::get_qa_legal_fail_risk(), [
            'high'   => __( 'High only', 'presshub-ai-editor' ),
            'medium' => __( 'Medium or High', 'presshub-ai-editor' ),
        ] );
        ?>
        <p class="description"><?php echo esc_html__( 'Default: High only. The reviewer rates each post Low, Medium or High legal risk; this is the lowest rating that fails the legal check.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** Render "When the SEO check fails". */
    public function render_qa_seo_action_field() {
        $this->render_choice_select( 'presshub_ai_qa_seo_action', PressHub_AI_Settings_Storage::get_qa_seo_action(), [
            'alert' => __( 'Alert only: publish and email the editor', 'presshub-ai-editor' ),
            'hold'  => __( 'Hold in Pending Review and email the editor', 'presshub-ai-editor' ),
        ] );
        ?>
        <p class="description"><?php echo esc_html__( 'Default: Alert only. Alert only publishes and emails the editor with the suggestions; Hold keeps the post in Pending Review. A post with no headline or no featured image always fails the SEO check.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /** Render "Minimum SEO score". */
    public function render_qa_seo_min_score_field() {
        $option = 'presshub_ai_qa_seo_min_score';
        $value  = PressHub_AI_Settings_Storage::get_qa_seo_min_score();
        ?>
        <input type="number" min="0" max="100" step="1" name="<?php echo esc_attr( $option ); ?>" id="presshub_ai_qa_seo_min_score" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
        <span class="description"><?php echo esc_html__( '/ 100', 'presshub-ai-editor' ); ?></span>
        <p class="description"><?php echo esc_html__( 'Default: 60. Lowest SEO score (0 - 100) that passes the SEO check. The score is the mean of the measured checks and the AI assessment.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /**
     * Render the QA Notify Editor checkbox.
     */
    public function render_qa_notify_editor_field() {
        $option  = 'presshub_ai_qa_notify_editor';
        $enabled = PressHub_AI_Settings_Storage::get_qa_notify_editor();
        ?>
        <input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="0" />
        <label for="presshub_ai_qa_notify_editor">
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="presshub_ai_qa_notify_editor" value="1" <?php checked( true, $enabled ); ?> />
            <?php echo esc_html__( 'Email the Editor when other QA checks fail (editorial score, SEO and review errors).', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description">
            <?php echo esc_html__( 'Default: Enabled. Sends an email with the score, AI critique feedback, author name, and direct post-edit link for other QA failures (editorial score, SEO and review errors). Legal warnings always go to all editors and administrators.', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    /**
     * Render the QA Editor Notification Email input.
     */
    public function render_qa_editor_email_field() {
        $option = 'presshub_ai_qa_editor_email';
        $value  = (string) get_option( $option, '' );
        ?>
        <input type="email" name="<?php echo esc_attr( $option ); ?>" id="presshub_ai_qa_editor_email" value="<?php echo esc_attr( $value ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" class="regular-text" />
        <p class="description">
            <?php echo esc_html__( 'Optional extra shared email address (for example a newsroom mailbox) that also receives QA failure alerts and the legal warning sent to all editors. Leave blank to warn all editor and administrator accounts only; other QA emails still fall back to the site admin email (', 'presshub-ai-editor' ); ?><code><?php echo esc_html( get_option( 'admin_email' ) ); ?></code><?php echo esc_html__( ').', 'presshub-ai-editor' ); ?>
        </p>
        <?php
    }

    /**
     * Render the Daily Briefing QA Review prompt template textarea.
     */
    public function render_qa_briefing_prompt_field() {
        $option  = 'presshub_ai_qa_briefing_prompt';
        $value   = (string) get_option( $option, '' );
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }
        $default = PressHub_AI_Prompt_Loader::get_briefing_qa_prompt();
        ?>
        <textarea name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" rows="8" class="large-text code" placeholder="<?php echo esc_attr( __( 'Leave empty to use the built-in default Daily Briefing QA review prompt...', 'presshub-ai-editor' ) ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
        <p>
            <button type="button" class="button button-secondary presshub-reset-prompt" data-target="<?php echo esc_attr( $option ); ?>" data-default="">
                <?php echo esc_html__( 'Clear / Reset Custom Prompt', 'presshub-ai-editor' ); ?>
            </button>
            <button type="button" class="button button-secondary presshub-show-default-prompt" data-target="<?php echo esc_attr( $option ); ?>" data-default="<?php echo esc_attr( $default ); ?>">
                <?php echo esc_html__( 'Load Default Template for Editing', 'presshub-ai-editor' ); ?>
            </button>
        </p>
        <p class="description">
            <?php echo wp_kses( __( 'User prompt template sent to the QA model when evaluating automated Daily Briefing roundups. Supports <code>{content}</code> placeholder.', 'presshub-ai-editor' ), [ 'code' => [] ] ); ?>
        </p>
        <?php
    }

    /**
     * Render the Tabbed Editorial QA Prompt Studio.
     * Provides primary tabs for Article QA Review Prompt and Daily Briefing QA Review Prompt,
     * pre-filled textareas, template load/clear actions, and empty prompt warning states.
     */
    public function render_qa_prompt_studio() {
        if ( ! class_exists( 'PressHub_AI_Prompt_Loader' ) ) {
            require_once __DIR__ . '/class-prompt-loader.php';
        }

        $default_article_prompt = PressHub_AI_Prompt_Loader::get_article_qa_prompt();
        $article_val            = (string) get_option( 'presshub_ai_qa_article_prompt', '' );
        ?>
        <p class="description"><?php echo esc_html__( 'The Daily Briefing QA prompt now sits with the briefing:', 'presshub-ai-editor' ); ?> <a href="<?php echo esc_url( PressHub_Settings_Sections::url( 'daily-briefing', 'briefing-text' ) ); ?>"><?php echo esc_html__( 'Daily Briefing Hub → Text story', 'presshub-ai-editor' ); ?></a></p>

        <!-- PANE 1: Article QA Prompt -->
        <div id="presshub-qa-pane-article" class="presshub-qa-pane">
            <textarea name="presshub_ai_qa_article_prompt" id="presshub_ai_qa_article_prompt" rows="9" class="large-text code presshub-qa-prompt-textarea" placeholder="<?php echo esc_attr__( 'Leave empty to use the built-in default Article QA review prompt...', 'presshub-ai-editor' ); ?>"><?php echo esc_textarea( $article_val ); ?></textarea>

            <p class="ph-margin-top-8px">
                <button type="button" class="button button-secondary presshub-show-default-prompt" data-target="presshub_ai_qa_article_prompt" data-default="<?php echo esc_attr( $default_article_prompt ); ?>">
                    <?php echo esc_html__( 'Load Default Template for Editing', 'presshub-ai-editor' ); ?>
                </button>
                <button type="button" class="button button-secondary presshub-reset-prompt" data-target="presshub_ai_qa_article_prompt" data-default="">
                    <?php echo esc_html__( 'Clear / Reset Custom Prompt', 'presshub-ai-editor' ); ?>
                </button>
            </p>

            <div class="ph-margin-top-8px presshub-empty-prompt-warning notice notice-warning inline<?php echo empty( trim( $article_val ) ) ? '' : ' presshub-is-hidden'; ?>">
                <p>⚠️ <strong><?php echo esc_html__( 'Note:', 'presshub-ai-editor' ); ?></strong> <?php echo esc_html__( 'When left empty, PressHub AI uses its built-in default prompt.', 'presshub-ai-editor' ); ?></p>
            </div>

            <p class="ph-margin-top-8px description">
                <?php echo wp_kses( __( 'User prompt template sent to the QA model when evaluating author articles. Evaluates factual clarity, grammar, structure, attribution, and balance. Supports <code>{content}</code> placeholder.', 'presshub-ai-editor' ), [ 'code' => [] ] ); ?>
            </p>
        </div>

        <?php
    }

    /**
     * Render the Daily Briefing QA Review gate notice & direct link in Tab 3.
     */
    public function render_briefing_qa_gate_notice() {
        $qa_enabled   = PressHub_AI_Settings_Storage::get_qa_enabled();
        $qa_briefings = PressHub_AI_Settings_Storage::get_qa_include_briefings();
        $min_score    = PressHub_AI_Settings_Storage::get_qa_min_score();
        ?>
        <p class="ph-margin-bottom-8px description">
            <?php
            if ( $qa_enabled && $qa_briefings ) {
                echo '<span class="ph-color-46b450 ph-vertical-align-middle dashicons dashicons-yes-alt"></span> <strong>' . esc_html__( 'Active', 'presshub-ai-editor' ) . '</strong> &mdash; ' . sprintf( /* translators: %d: minimum QA score out of 100. */ esc_html__( 'Automated Daily Briefing posts are evaluated by the QA Reviewer and require a minimum score of %d/100 to publish.', 'presshub-ai-editor' ), (int) $min_score );
            } elseif ( $qa_enabled ) {
                echo '<span class="ph-color-dba617 ph-vertical-align-middle dashicons dashicons-info"></span> <strong>' . esc_html__( 'Exempt from QA Gate', 'presshub-ai-editor' ) . '</strong> &mdash; ' . esc_html__( 'QA Gate is enabled for author posts, but Daily Briefings are currently set to bypass the gate.', 'presshub-ai-editor' );
            } else {
                echo '<span class="ph-color-72777c ph-vertical-align-middle dashicons dashicons-marker"></span> <strong>' . esc_html__( 'Disabled Globally', 'presshub-ai-editor' ) . '</strong> &mdash; ' . esc_html__( 'The AI Editorial QA Review System is currently disabled.', 'presshub-ai-editor' );
            }
            ?>
        </p>
        <p>
            <a href="<?php echo esc_url( PressHub_Settings_Sections::url( 'writing-qa', 'qa-gate' ) ); ?>" class="button button-secondary presshub-qa-gate-link">
                <?php echo esc_html__( 'Configure the QA review gate →', 'presshub-ai-editor' ); ?>
            </a>
        </p>
        <?php
    }



    // ------------------------------------------------------------------
    // P4 helpers.
    // ------------------------------------------------------------------

    /**
     * Mask a secret for display: prefix + '••••••••' + last 4 characters.
     */
    public static function mask_key( $key ): string {
        require_once __DIR__ . '/class-provider-store.php';
        return PressHub_AI_Provider_Store::mask_key( $key );
    }

    // ------------------------------------------------------------------
    // Issue #132: Editorial Memory Render Fields
    // ------------------------------------------------------------------

    public function render_memory_enabled_field() {
        $option = 'presshub_ai_memory_enabled';
        $value  = PressHub_AI_Settings_Storage::get_memory_enabled();
        ?>
        <label>
            <input type="hidden" name="presshub_ai_memory_enabled_present" value="1" />
            <input type="checkbox" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="1" <?php checked( true, $value ); ?> />
            <?php echo esc_html__( 'Enable editorial memory stream (recent daily digests and background weekly rollups).', 'presshub-ai-editor' ); ?>
        </label>
        <p class="description"><?php echo esc_html__( 'When disabled, generations use only that day&#39;s harvested articles.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_memory_daily_days_field() {
        $option = 'presshub_ai_memory_daily_days';
        $value  = PressHub_AI_Settings_Storage::get_memory_daily_days();
        ?>
        <input type="number" min="0" max="14" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Number of recent days covered as daily story digests (0 - 14 days, default: 7).', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_memory_background_days_field() {
        $option = 'presshub_ai_memory_background_days';
        $value  = PressHub_AI_Settings_Storage::get_memory_background_days();
        ?>
        <input type="number" min="0" max="90" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Background window covered as weekly rollups (0 - 90 days, >= recent days, default: 30).', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_memory_briefing_budget_chars_field() {
        $option = 'presshub_ai_memory_briefing_budget_chars';
        $value  = PressHub_AI_Settings_Storage::get_memory_briefing_budget_chars();
        ?>
        <input type="number" min="0" max="60000" step="100" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="regular-text" />
        <p class="description"><?php echo esc_html__( 'Maximum character budget for memory context injected into daily briefing prompt (0 - 60,000, default: 12,000).', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_memory_podcast_budget_chars_field() {
        $option = 'presshub_ai_memory_podcast_budget_chars';
        $value  = PressHub_AI_Settings_Storage::get_memory_podcast_budget_chars();
        ?>
        <input type="number" min="0" max="60000" step="100" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="regular-text" />
        <p class="description"><?php echo esc_html__( 'Maximum character budget for memory context injected into podcast prompt (0 - 60,000, default: 6,000).', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    public function render_memory_retention_days_field() {
        $option = 'presshub_ai_memory_retention_days';
        $value  = PressHub_AI_Settings_Storage::get_memory_retention_days();
        ?>
        <input type="number" min="30" max="730" name="<?php echo esc_attr( $option ); ?>" id="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="small-text" />
        <p class="description"><?php echo esc_html__( 'Retention period before old memory entries and links are pruned (30 - 730 days, default: 180).', 'presshub-ai-editor' ); ?></p>
        <?php
    }

}
