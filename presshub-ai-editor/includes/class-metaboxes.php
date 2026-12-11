<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-settings-storage.php';

class PressHub_AI_Metaboxes {
    public function __construct() {
        add_action( 'add_meta_boxes', [ $this, 'add_coauthor_metabox' ] );
        add_action( 'add_meta_boxes', [ $this, 'add_podcast_metabox' ], 10, 2 );
        add_action( 'save_post', [ $this, 'save_podcast_metabox_data' ] );
        add_action( 'save_post', [ $this, 'save_post_data' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
    }

    public function enqueue_assets( $hook ) {
        if ( 'post.php' !== $hook && 'post-new.php' !== $hook ) {
            return;
        }
        wp_enqueue_style( 'presshub-ai-admin-css', PRESSHUB_AI_URL . 'assets/admin.css', [], PRESSHUB_AI_VERSION );
        wp_enqueue_script( 'presshub-ai-admin-js', PRESSHUB_AI_URL . 'assets/admin.js', [ 'jquery', 'wp-i18n', 'wp-api-fetch' ], PRESSHUB_AI_VERSION, true );

        wp_localize_script( 'presshub-ai-admin-js', 'presshubAI', [
            'ajax_url'     => admin_url( 'admin-ajax.php' ),
            'nonce'        => wp_create_nonce( 'presshub_ai_nonce' ),
            'qa_min_score' => class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_qa_min_score() : 80,
        ] );
    }

    public function add_coauthor_metabox() {
        add_meta_box(
            'presshub_ai_coauthor',
            __( 'AI Co-Author & Editorial Review', 'presshub-ai-editor' ),
            [ $this, 'render_metabox' ],
            'post',
            'normal',
            'high'
        );
    }

    public function render_metabox( $post ) {
        $scorecard = get_post_meta( $post->ID, '_presshub_ai_scorecard', true );
        // QA gate verdicts, history and "Publish anyway" (2.50.0), first in the box.
        $gate_panel = class_exists( 'PressHub_AI_QA_Held_Admin' ) ? PressHub_AI_QA_Held_Admin::metabox_slot( (int) $post->ID ) : '';
        // The gate panel already shows the latest editorial and legal result.
        $show_legacy_scorecard = false === strpos( $gate_panel, 'presshub-qa-gate-panel' );
        ?>
        <div class="presshub-ai-container">
            <?php echo $gate_panel; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in metabox_html(). ?>
            <h3><?php echo esc_html__( 'Multi-Modal Source Material', 'presshub-ai-editor' ); ?></h3>
            <label for="presshub-ai-files"><?php echo esc_html__( 'Attach research files (PDF, DOCX, MP3, MP4, WAV, M4A)', 'presshub-ai-editor' ); ?></label>
            <input type="file" id="presshub-ai-files" multiple accept=".pdf,.docx,.mp3,.mp4,.wav,.m4a" style="margin-bottom: 10px; display: block;" />
            <label for="presshub-ai-sources"><?php echo esc_html__( 'Or paste URLs / notes', 'presshub-ai-editor' ); ?></label>
            <?php $max_source_chars = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_coauthor_max_source_chars() : 200000; ?>
            <textarea id="presshub-ai-sources" rows="4" maxlength="<?php echo esc_attr( (string) $max_source_chars ); ?>" style="width:100%;" placeholder="<?php echo esc_attr__( 'Paste notes or URLs here...', 'presshub-ai-editor' ); ?>"></textarea>

            <h3><label for="presshub-ai-instructions"><?php echo esc_html__( 'Journalist Instructions', 'presshub-ai-editor' ); ?></label></h3>
            <p class="description"><?php echo esc_html__( 'What should the AI focus on in this draft?', 'presshub-ai-editor' ); ?></p>
            <textarea id="presshub-ai-instructions" rows="2" maxlength="5000" style="width:100%;"></textarea>

            <?php $this->render_preset_selector(); ?>

            <button type="button" id="presshub-ai-generate-draft" class="button button-primary" data-post-id="<?php echo esc_attr( $post->ID ); ?>" style="margin-top: 10px;">
                <?php echo esc_html__( 'Generate Initial Draft', 'presshub-ai-editor' ); ?>
            </button>
            <span id="presshub-ai-draft-spinner" class="spinner" role="status"><span class="screen-reader-text"></span></span>

            <hr />

            <h3><?php echo esc_html__( 'Editorial Scorecard', 'presshub-ai-editor' ); ?></h3>
            <button type="button" id="presshub-ai-run-review" class="button" data-post-id="<?php echo esc_attr( $post->ID ); ?>">
                <?php echo esc_html__( 'Run AI Editorial Review', 'presshub-ai-editor' ); ?>
            </button>
            <span id="presshub-ai-review-spinner" class="spinner" role="status"><span class="screen-reader-text"></span></span>

            <div id="presshub-ai-scorecard-results" style="margin-top: 15px;">
                <?php if ( $show_legacy_scorecard && is_array( $scorecard ) && isset( $scorecard['score'] ) && is_numeric( $scorecard['score'] ) ) : ?>
                    <?php
                    // ME-4 / F-23: color-coded tone classes mirror the
                    // admin.js renderer (red < 50, yellow 50-min_score, green >= min_score).
                    $score     = (int) $scorecard['score'];
                    $min_score = class_exists( 'PressHub_AI_Settings_Storage' ) ? PressHub_AI_Settings_Storage::get_qa_min_score() : 80;
                    $tone      = $score < 50 ? 'presshub-score-low' : ( $score < $min_score ? 'presshub-score-mid' : 'presshub-score-high' );
                    $libel_risk = isset( $scorecard['libel_risk'] ) && is_string( $scorecard['libel_risk'] ) && '' !== trim( $scorecard['libel_risk'] ) ? trim( $scorecard['libel_risk'] ) : '';
                    $legal_concerns = isset( $scorecard['legal_concerns'] ) && is_string( $scorecard['legal_concerns'] ) ? trim( $scorecard['legal_concerns'] ) : '';
                    ?>
                    <div class="scorecard-box <?php echo esc_attr( $tone ); ?>">
                        <span class="presshub-score-badge" aria-hidden="true"><?php echo esc_html( $score . '/100' ); ?></span>
                        <strong><?php
                            /* translators: %s: numeric score 0-100. */
                            echo esc_html( sprintf( __( 'Score: %s/100', 'presshub-ai-editor' ), $score ) );
                        ?></strong>
                        <?php if ( '' !== $libel_risk ) : ?>
                            <?php $libel_class = 'presshub-libel-' . strtolower( $libel_risk ); ?>
                            <span class="presshub-libel-badge <?php echo esc_attr( $libel_class ); ?>">
                                <?php
                                /* translators: %s: libel risk rating (Low, Medium, High). */
                                echo esc_html( sprintf( __( 'Libel Risk: %s', 'presshub-ai-editor' ), $libel_risk ) );
                                ?>
                            </span>
                        <?php endif; ?>
                        <?php if ( isset( $scorecard['feedback'] ) && is_string( $scorecard['feedback'] ) ) : ?>
                            <p><?php echo esc_html( $scorecard['feedback'] ); ?></p>
                        <?php endif; ?>
                        <?php if ( '' !== $legal_concerns && 'None identified' !== $legal_concerns ) : ?>
                            <div class="presshub-legal-concerns">
                                <strong><?php echo esc_html__( 'Legal Concerns:', 'presshub-ai-editor' ); ?></strong>
                                <p><?php echo esc_html( $legal_concerns ); ?></p>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>

            <?php
            // Separate SEO score; rendered by admin.js from the saved review.
            $seo_review = get_post_meta( $post->ID, '_presshub_ai_seo_review', true );
            ?>
            <div id="presshub-ai-seo-results" style="margin-top: 10px;"<?php if ( is_array( $seo_review ) && isset( $seo_review['seo_score'] ) ) : ?> data-seo="<?php echo esc_attr( wp_json_encode( $seo_review ) ); ?>"<?php endif; ?>></div>

            <hr />
            <h3><?php echo esc_html__( 'AI Featured Image Studio', 'presshub-ai-editor' ); ?></h3>
            <p class="description">
                <?php echo esc_html__( 'Pick a prompt template, draft an image prompt from the article text, synthesize the image, and assign it as the featured image.', 'presshub-ai-editor' ); ?>
            </p>

            <?php $this->render_image_template_picker( $post ); ?>

            <div class="presshub-image-studio-actions" style="margin-bottom: 12px; display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                <button type="button" id="presshub-ai-draft-image-prompt" class="button" data-post-id="<?php echo esc_attr( $post->ID ); ?>">
                    <span class="dashicons dashicons-admin-customizer" style="vertical-align: middle; margin-right: 4px;"></span>
                    <?php echo esc_html__( 'Draft Image Prompt from Content', 'presshub-ai-editor' ); ?>
                </button>
                <button type="button" id="presshub-ai-generate-image-btn" class="button button-primary" data-post-id="<?php echo esc_attr( $post->ID ); ?>">
                    <span class="dashicons dashicons-format-image" style="vertical-align: middle; margin-right: 4px;"></span>
                    <?php echo esc_html__( 'Generate Image', 'presshub-ai-editor' ); ?>
                </button>
                <span id="presshub-ai-image-spinner" class="spinner" role="status" style="float: none; margin: 0;"><span class="screen-reader-text"></span></span>
            </div>

            <div class="presshub-image-studio-prompt-wrap" style="margin-bottom: 15px;">
                <label for="presshub-ai-image-prompt" style="display: block; font-weight: 600; margin-bottom: 5px;">
                    <?php echo esc_html__( 'Visual Image Prompt (editable):', 'presshub-ai-editor' ); ?>
                </label>
                <?php
                $current_img_prompt = (string) get_post_meta( $post->ID, '_presshub_ai_image_prompt', true );
                wp_nonce_field( 'presshub_ai_image_prompt_save', 'presshub_ai_image_prompt_nonce' );
                ?>
                <textarea id="presshub-ai-image-prompt" name="presshub_ai_image_prompt" rows="3" style="width: 100%; font-size: 13px; line-height: 1.4;" placeholder="<?php echo esc_attr__( 'Click "Draft Image Prompt from Content" or enter a custom prompt...', 'presshub-ai-editor' ); ?>"><?php echo esc_textarea( $current_img_prompt ); ?></textarea>
            </div>

            <?php
            $thumb_id  = (int) get_post_thumbnail_id( $post->ID );
            $thumb_url = $thumb_id ? wp_get_attachment_image_url( $thumb_id, 'medium_large' ) : '';
            ?>
            <div id="presshub-ai-image-preview-container" style="display: <?php echo $thumb_url ? 'block' : 'none'; ?>; margin-top: 15px;">
                <label style="display: block; font-weight: 600; margin-bottom: 8px;">
                    <?php echo esc_html__( 'Featured Image Preview:', 'presshub-ai-editor' ); ?>
                </label>
                <div class="presshub-image-studio-card" style="border: 1px solid #ccd0d4; background: #fff; padding: 12px; border-radius: 4px; max-width: 500px;">
                    <img id="presshub-ai-image-preview-img" src="<?php echo esc_url( $thumb_url ); ?>" alt="<?php echo esc_attr__( 'Featured Image Preview', 'presshub-ai-editor' ); ?>" style="max-width: 100%; height: auto; display: block; border-radius: 3px; margin-bottom: 10px;" />
                    
                    <div class="presshub-image-studio-card-actions" style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                        <button type="button" id="presshub-ai-set-featured-btn" class="button button-secondary" data-post-id="<?php echo esc_attr( $post->ID ); ?>" data-attachment-id="<?php echo esc_attr( $thumb_id ); ?>" <?php echo $thumb_id ? '' : 'disabled'; ?>>
                            <?php echo esc_html__( 'Set as Featured Image', 'presshub-ai-editor' ); ?>
                        </button>
                        <span id="presshub-ai-image-status" style="font-weight: 600; font-size: 13px;"></span>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Featured Image Studio: the drafting-template dropdown and its editable
     * text. Picking a template fills the text box; "Draft Image Prompt from
     * Content" sends the (edited) text; "Save as new template" adds it to
     * the shared list. Template data is embedded as JSON for admin.js.
     */
    private function render_image_template_picker( $post ): void {
        require_once __DIR__ . '/class-image-prompt-templates.php';
        $templates = PressHub_AI_Image_Prompt_Templates::get_all();
        if ( empty( $templates ) ) {
            return;
        }

        $selected = (string) get_post_meta( $post->ID, PressHub_AI_Image_Prompt_Templates::POST_META, true );
        $ids      = array_column( $templates, 'id' );
        if ( '' === $selected || ! in_array( $selected, $ids, true ) ) {
            $selected = PressHub_AI_Image_Prompt_Templates::DEFAULT_ID;
        }

        $payload = PressHub_AI_Image_Prompt_Templates::client_payload();
        $selected_text = '';
        foreach ( $templates as $tpl ) {
            if ( $tpl['id'] === $selected ) {
                $selected_text = $tpl['template'];
            }
        }
        ?>
        <div class="presshub-image-studio-templates" id="presshub-ai-image-templates" data-templates="<?php echo esc_attr( wp_json_encode( $payload ) ); ?>">
            <label for="presshub-ai-image-template-select" class="presshub-image-studio-label">
                <?php echo esc_html__( 'Prompt template:', 'presshub-ai-editor' ); ?>
            </label>
            <div class="presshub-image-studio-template-row">
                <select id="presshub-ai-image-template-select">
                    <optgroup label="<?php echo esc_attr__( 'Built-in', 'presshub-ai-editor' ); ?>">
                        <?php foreach ( $templates as $tpl ) : if ( empty( $tpl['builtin'] ) ) { continue; } ?>
                            <option value="<?php echo esc_attr( $tpl['id'] ); ?>" <?php selected( $selected, $tpl['id'] ); ?>><?php echo esc_html( $tpl['name'] ); ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                    <optgroup label="<?php echo esc_attr__( 'Saved templates', 'presshub-ai-editor' ); ?>" id="presshub-ai-image-template-custom-group">
                        <?php foreach ( $templates as $tpl ) : if ( ! empty( $tpl['builtin'] ) ) { continue; } ?>
                            <option value="<?php echo esc_attr( $tpl['id'] ); ?>" <?php selected( $selected, $tpl['id'] ); ?>><?php echo esc_html( $tpl['name'] ); ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                </select>
                <button type="button" class="button-link" id="presshub-ai-image-template-toggle" aria-expanded="false" aria-controls="presshub-ai-image-template-editor">
                    <?php echo esc_html__( 'View / edit template', 'presshub-ai-editor' ); ?>
                </button>
            </div>
            <div id="presshub-ai-image-template-editor" class="presshub-image-studio-template-editor" hidden>
                <p class="description">
                    <?php echo esc_html__( 'These are the instructions the AI follows when it drafts the image prompt from the article. {title} and {content} are replaced with the article. Edits apply to the next draft; save them as a new template to reuse them.', 'presshub-ai-editor' ); ?>
                </p>
                <textarea id="presshub-ai-image-template-text" rows="10"><?php echo esc_textarea( $selected_text ); ?></textarea>
                <div class="presshub-image-studio-template-actions">
                    <input type="text" id="presshub-ai-image-template-name" maxlength="<?php echo esc_attr( PressHub_AI_Image_Prompt_Templates::MAX_NAME_LEN ); ?>" placeholder="<?php echo esc_attr__( 'New template name', 'presshub-ai-editor' ); ?>" />
                    <button type="button" class="button" id="presshub-ai-image-template-save"><?php echo esc_html__( 'Save as new template', 'presshub-ai-editor' ); ?></button>
                    <button type="button" class="button-link" id="presshub-ai-image-template-reset"><?php echo esc_html__( 'Undo my edits', 'presshub-ai-editor' ); ?></button>
                    <button type="button" class="button-link button-link-delete" id="presshub-ai-image-template-delete" hidden><?php echo esc_html__( 'Delete this template', 'presshub-ai-editor' ); ?></button>
                    <span id="presshub-ai-image-template-status" class="presshub-image-studio-template-status" role="status"></span>
                </div>
                <?php if ( class_exists( 'PressHub_Capabilities' ) && class_exists( 'PressHub_Settings_Sections' ) && current_user_can( PressHub_Capabilities::manage() ) ) : ?>
                    <p class="description presshub-image-studio-manage-link">
                        <a href="<?php echo esc_url( PressHub_Settings_Sections::url( 'writing-qa', 'featured-images' ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html__( 'Manage all templates in Settings', 'presshub-ai-editor' ); ?><span class="screen-reader-text"> <?php echo esc_html__( '(opens in a new tab)', 'presshub-ai-editor' ); ?></span><span aria-hidden="true" class="dashicons dashicons-external presshub-image-studio-external"></span></a>
                    </p>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /**
     * Render the per-request "Author Style Preset" dropdown (design doc
     * §4.1). Options: a sentinel first option, then the author's enabled
     * presets, then enabled plugin defaults the author hasn't disabled
     * (labelled " (default)"). Preselects the author's default preset
     * slug. The plugin-default library is seeded lazily on first load.
     */
    private function render_preset_selector(): void {
        $user_id = (int) get_current_user_id();

        if ( ! class_exists( 'PressHub_AI_Preset_Store' ) ) {
            require_once __DIR__ . '/class-preset-sanitizer.php';
            require_once __DIR__ . '/class-preset-store.php';
        }

        // Seed the curated plugin defaults lazily when the option has
        // never been written (idempotent — existing data is untouched).
        if ( false === get_option( PressHub_AI_Preset_Store::OPTION_DEFAULT_PRESETS, false ) ) {
            PressHub_AI_Preset_Store::seed_plugin_defaults();
        }

        $author_presets  = PressHub_AI_Preset_Store::get_author_presets( $user_id );
        $plugin_defaults = PressHub_AI_Preset_Store::get_plugin_defaults();
        $disabled        = PressHub_AI_Preset_Store::get_disabled_defaults( $user_id );
        $default_slug    = PressHub_AI_Preset_Store::get_author_default_slug( $user_id );

        $options = [];
        $seen    = [];
        // slug => bare display name, used to render the effective default
        // in the label (ME-7 / F-05).
        $name_map = [];

        foreach ( $author_presets as $preset ) {
            if ( empty( $preset['enabled'] ) ) {
                continue;
            }
            $seen[ $preset['slug'] ] = true;
            $name_map[ $preset['slug'] ] = $preset['name'];
            $options[] = [ 'value' => $preset['slug'], 'label' => $preset['name'] ];
        }

        // First enabled plugin default the author hasn't disabled — the
        // fallback that applies when no author default slug is set.
        $first_plugin_default_name = '';
        foreach ( $plugin_defaults as $preset ) {
            if ( empty( $preset['enabled'] ) ) {
                continue;
            }
            if ( in_array( $preset['slug'], $disabled, true ) ) {
                continue;
            }
            // On a slug collision the author's own preset wins.
            if ( isset( $seen[ $preset['slug'] ] ) ) {
                continue;
            }
            $seen[ $preset['slug'] ] = true;
            if ( $first_plugin_default_name === '' ) {
                $first_plugin_default_name = $preset['name'];
            }
            $name_map[ $preset['slug'] ] = $preset['name'];
            $options[] = [
                'value' => $preset['slug'],
                /* translators: appended to a plugin-default preset label. */
                'label' => $preset['name'] . __( ' (default)', 'presshub-ai-editor' ),
            ];
        }

        $selected = ( $default_slug !== '' && isset( $seen[ $default_slug ] ) )
            ? $default_slug
            : '__plugin_default__';

        // The name of the preset that applies when the journalist does not
        // pick one explicitly: the author's default when set, else the
        // first enabled plugin default (mirrors the resolver's fallback).
        $default_name = '';
        if ( $default_slug !== '' && isset( $name_map[ $default_slug ] ) ) {
            $default_name = $name_map[ $default_slug ];
        } elseif ( $first_plugin_default_name !== '' ) {
            $default_name = $first_plugin_default_name;
        }
        ?>
        <h3><label for="presshub-ai-preset"><?php
            if ( $default_name !== '' ) {
                /* translators: %s: display name of the effective default preset. */
                echo esc_html( sprintf( __( 'Author Style Preset (default: %s)', 'presshub-ai-editor' ), $default_name ) );
            } else {
                echo esc_html__( 'Author Style Preset', 'presshub-ai-editor' );
            }
        ?></label></h3>
        <select id="presshub-ai-preset" name="instruction_preset_id" style="width:100%;">
            <option value="__plugin_default__"<?php echo $selected === '__plugin_default__' ? ' selected="selected"' : ''; ?>><?php echo esc_html__( '— Use my default —', 'presshub-ai-editor' ); ?></option>
            <?php foreach ( $options as $option ) : ?>
                <option value="<?php echo esc_attr( $option['value'] ); ?>"<?php echo $selected === $option['value'] ? ' selected="selected"' : ''; ?>><?php echo esc_html( $option['label'] ); ?></option>
            <?php endforeach; ?>
        </select>
        <p class="description"><?php echo esc_html__( 'Pick a preset to influence the system prompt. The per-article instructions above still take precedence in the user prompt.', 'presshub-ai-editor' ); ?></p>
        <?php
    }

    /**
     * Add podcast script and audio editor metabox for podcast briefing posts.
     *
     * @param string   $post_type Current post type.
     * @param \WP_Post $post      Current post object.
     */
    public function add_podcast_metabox( $post_type, $post ) {
        if ( 'post' !== $post_type || ! is_object( $post ) ) {
            return;
        }
        $type = get_post_meta( $post->ID, '_presshub_briefing_type', true );
        if ( 'podcast' !== $type ) {
            return;
        }

        add_meta_box(
            'presshub_ai_podcast_editor',
            __( 'PressHub Podcast Audio & Script Editor', 'presshub-ai-editor' ),
            [ $this, 'render_podcast_metabox' ],
            'post',
            'normal',
            'high'
        );
    }

    /**
     * Render the podcast dialogue script editor metabox.
     *
     * @param \WP_Post $post Current post object.
     */
    public function render_podcast_metabox( $post ) {
        $audio_url = (string) get_post_meta( $post->ID, '_presshub_audio_url', true );
        $script    = (string) get_post_meta( $post->ID, '_presshub_podcast_script', true );
        $date      = (string) get_post_meta( $post->ID, '_presshub_briefing_date', true );
        $edition   = (string) get_post_meta( $post->ID, '_presshub_briefing_edition', true );

        // If meta script is missing, try loading from saved snapshot
        if ( empty( $script ) && class_exists( 'PressHub_AI_Podcast_Producer' ) ) {
            $producer = new PressHub_AI_Podcast_Producer();
            $script = (string) $producer->get_script( $date, $edition ?: 'morning' );
        }

        wp_nonce_field( 'presshub_podcast_save_script', 'presshub_podcast_save_nonce' );
        ?>
        <div class="presshub-podcast-editor-container" style="padding: 10px 0;">
            <?php
            // 2.106.0: the prompt version this episode's script was written with.
            if ( class_exists( 'PressHub_AI_Prompt_Versions' ) ) {
                echo PressHub_AI_Prompt_Versions::render_post_refs( (int) $post->ID, 'podcast_script' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in render_post_refs().
            }
            ?>
            <?php if ( ! empty( $audio_url ) ) : ?>
                <div style="margin-bottom: 15px;">
                    <label style="display:block; font-weight: 600; margin-bottom: 5px;"><?php echo esc_html__( 'Current Podcast Audio Preview:', 'presshub-ai-editor' ); ?></label>
                    <audio id="presshub-podcast-audio-player" controls src="<?php echo esc_url( $audio_url ); ?>" style="width: 100%; max-width: 600px;"></audio>
                </div>
            <?php endif; ?>

            <label for="presshub_podcast_script" style="display:block; font-weight: 600; margin-bottom: 5px;">
                <?php echo esc_html__( 'Podcast Dialogue Script:', 'presshub-ai-editor' ); ?>
            </label>
            <p class="description" style="margin-bottom: 10px;">
                <?php echo esc_html__( 'You can edit the dialogue script below. Once edited, click "Regenerate Audio from Script" to re-synthesize the voice audio and update this post.', 'presshub-ai-editor' ); ?>
            </p>
            <textarea id="presshub_podcast_script" name="presshub_podcast_script" rows="14" style="width: 100%; font-family: monospace; font-size: 13px; line-height: 1.5; padding: 10px;"><?php echo esc_textarea( $script ); ?></textarea>

            <div style="margin-top: 15px; display: flex; align-items: center; gap: 12px; flex-wrap: wrap;">
                <button type="button" id="presshub-regenerate-podcast-btn" class="button button-primary" data-post-id="<?php echo esc_attr( $post->ID ); ?>">
                    <?php echo esc_html__( 'Regenerate Audio from Script', 'presshub-ai-editor' ); ?>
                </button>
                <span id="presshub-regenerate-podcast-spinner" class="spinner" role="status" style="float:none; margin:0;"><span class="screen-reader-text"></span></span>
                <span id="presshub-regenerate-podcast-status" style="font-weight: 600;"></span>
            </div>
        </div>
        <?php
    }

    /**
     * Save dialogue script changes when saving a podcast post.
     *
     * @param int $post_id Post ID.
     */
    public function save_podcast_metabox_data( $post_id ) {
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }
        if ( ! isset( $_POST['presshub_podcast_save_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['presshub_podcast_save_nonce'] ) ), 'presshub_podcast_save_script' ) ) {
            return;
        }
        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            return;
        }
        if ( isset( $_POST['presshub_podcast_script'] ) ) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- free-form podcast script text; stored as post meta and escaped on output.
            $script = wp_unslash( $_POST['presshub_podcast_script'] );
            update_post_meta( $post_id, '_presshub_podcast_script', $script );
        }
    }

    /**
     * Save AI Featured Image prompt when saving a post.
     *
     * @param int $post_id Post ID.
     */
    public function save_post_data( $post_id ) {
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }
        if ( ! isset( $_POST['presshub_ai_image_prompt_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['presshub_ai_image_prompt_nonce'] ) ), 'presshub_ai_image_prompt_save' ) ) {
            return;
        }
        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            return;
        }
        if ( isset( $_POST['presshub_ai_image_prompt'] ) ) {
            $prompt = sanitize_textarea_field( wp_unslash( $_POST['presshub_ai_image_prompt'] ) );
            update_post_meta( $post_id, '_presshub_ai_image_prompt', $prompt );
        }
    }
}
