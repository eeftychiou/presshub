<?php
/**
 * PressHub_AI_Journalist_Research_Profile — the research-article profile of
 * the reusable AI journalist drafting pipeline (#428 revision 4, #430 slice 1).
 *
 * The pipeline core is generic. This profile owns the work-request shape of a
 * #411 research article, the sample work request used by Preview, and the
 * profile's final code checks: verified-link allowlist, exact quote check,
 * Πηγές construction/consistency, unsafe web-code filtering and configured
 * length/structure. Slice 1 ships only this profile and preview mode.
 *
 * @package PressHub_AI_Editor
 * @since 2.118.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Journalist_Research_Profile {

    const OUTPUT_TYPE = 'research_article';

    /** Default length rules (#411 default 450–900 words). */
    const MIN_WORDS = 450;
    const MAX_WORDS = 900;

    /**
     * A sample work request for Preview: two verified external sources with
     * enough text to produce a short Greek article.
     *
     * @return array
     */
    public static function sample_work_request(): array {
        $sources = [
            [
                'id'        => 's1',
                'title'     => 'Αλλαγές στους κεντρικούς δρόμους της Λευκωσίας',
                'url'       => 'https://news.example.cy/road-changes',
                'publisher' => 'Πολιτική Ενημέρωση',
                'date'      => '2026-12-19',
                'language'    => 'el',
                'type'        => 'fetched_page',
                'source_type' => 'web_search',
                'text'        => 'Η δημοτική αρχή ανακοίνωσε νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της πόλης. Η αλλαγή ισχύει από τη Δευτέρα και θα διαρκέσει έξι εβδομάδες. Οι λεωφορειακές γραμμές 11 και 14 αλλάζουν διαδρομή και η δημοτική αστυνομία θα ρυθμίζει την κίνηση στις διασταυρώσεις.',
            ],
            [
                'id'          => 's2',
                'title'       => 'Αντιδράσεις για τις κυκλοφοριακές αλλαγές',
                'url'         => 'https://news.example.cy/city-response',
                'publisher'   => 'Πολιτική Ενημέρωση',
                'date'        => '2026-12-19',
                'language'    => 'el',
                'type'        => 'fetched_page',
                'source_type' => 'web_search',
                'text'      => 'Έμποροι και κάτοικοι ζητούν διαφάνεια και έγκαιρη ενημέρωση για τις αλλαγές. Ο εκπρόσωπος των εμπόρων δήλωσε ότι οι ρυθμίσεις πρέπει να συνοδευτούν από μέτρα στήριξης. Ο δήμος υποσχέθηκε καθημερινή ενημέρωση του κοινού.',
            ],
        ];
        return self::normalize( [
            'post_id'               => 0,
            'date'                  => function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' ),
            'topic_key'             => 'sample-road-changes',
            'story_key'             => 'road-changes',
            'story_summary'         => 'Νέες κυκλοφοριακές ρυθμίσεις στο κέντρο της Λευκωσίας από τη Δευτέρα και οι αντιδράσεις εμπόρων και κατοίκων.',
            'key_names'             => [
                'el' => [ 'Λευκωσία', 'κυκλοφοριακές ρυθμίσεις' ],
                'en' => [ 'Nicosia', 'traffic changes' ],
                'tr' => [ 'Lefkoşa', 'trafik düzenlemesi' ],
            ],
            'matched_entities'      => [ 'Δήμος Λευκωσίας', 'έμποροι', 'κάτοικοι' ],
            'brief'                 => [
                'title'           => 'Αλλαγές στην κυκλοφορία στο κέντρο της Λευκωσίας',
                'angle'           => 'Τι αλλάζει από τη Δευτέρα και πώς αντιδρούν έμποροι και κάτοικοι',
                'questions'       => [
                    'Ποιες είναι οι νέες κυκλοφοριακές ρυθμίσεις και από πότε ισχύουν;',
                    'Πώς αντιδρούν οι έμποροι και οι κάτοικοι;',
                ],
                'search_queries'  => [],
                'memory_queries'  => [],
            ],
            'evidence_pack'         => [
                'notes' => 'Το θέμα καλύπτεται από δύο δημοσιευμένες πηγές τοπικής ενημέρωσης με απευθείας αποσπάσματα.',
            ],
            'verified_sources'      => $sources,
            'limits'                => [],
            'settings'              => [],
            'approver'              => 0,
            'mode'                  => 'preview',
            'current_draft_version' => null,
        ] );
    }

    /**
     * Normalize and validate a work request (no post, no email, no token).
     *
     * @param array $request Raw request.
     * @return array Normalized request.
     */
    public static function normalize( array $request ): array {
        $brief = is_array( $request['brief'] ?? null ) ? $request['brief'] : [];
        $pack  = $request['evidence_pack'] ?? [];
        if ( is_string( $pack ) ) {
            $pack = [ 'notes' => $pack ];
        }
        if ( ! is_array( $pack ) ) {
            $pack = [];
        }
        $sources = [];
        foreach ( (array) ( $request['verified_sources'] ?? [] ) as $source ) {
            if ( ! is_array( $source ) ) {
                continue;
            }
            $id = sanitize_key( (string) ( $source['id'] ?? ( $source['ref'] ?? '' ) ) );
            if ( '' === $id ) {
                $id = 's' . ( count( $sources ) + 1 );
            }
            $source_title = sanitize_text_field( (string) ( $source['title'] ?? '' ) );
            $source_type  = sanitize_key( (string) ( $source['source_type'] ?? '' ) );
            $publisher    = sanitize_text_field( (string) ( $source['publisher'] ?? '' ) );
            if ( 'archive' === $source_type ) {
                $publisher = 'PressHub';
            } elseif ( 'social_post' === $source_type ) {
                // The title already is "@account (platform)".
                $publisher = '';
            }
            if ( '' === $publisher && 'social_post' !== $source_type ) {
                $publisher = sanitize_text_field( (string) ( $source_type ) );
            }
            $sources[] = [
                'id'          => $id,
                'title'       => $source_title,
                'url'         => esc_url_raw( (string) ( $source['url'] ?? '' ) ),
                'publisher'   => $publisher,
                'date'        => sanitize_text_field( (string) ( $source['date'] ?? '' ) ),
                'language'    => sanitize_text_field( (string) ( $source['language'] ?? '' ) ),
                'type'        => sanitize_key( (string) ( $source['type'] ?? ( $source['kind'] ?? 'fetched_page' ) ) ),
                'source_type' => $source_type,
                'text'        => (string) ( $source['text'] ?? ( $source['content'] ?? ( $source['snippet'] ?? '' ) ) ),
            ];
        }
        $pack_sources = [];
        foreach ( (array) ( $pack['sources'] ?? [] ) as $source ) {
            if ( ! is_array( $source ) ) {
                continue;
            }
            $pack_sources[] = [
                'id'      => sanitize_key( (string) ( $source['id'] ?? ( $source['ref'] ?? '' ) ) ),
                'title'   => sanitize_text_field( (string) ( $source['title'] ?? '' ) ),
                'url'     => esc_url_raw( (string) ( $source['url'] ?? '' ) ),
                'kind'    => sanitize_key( (string) ( $source['kind'] ?? $source['source_type'] ?? '' ) ),
                'content' => (string) ( $source['content'] ?? ( $source['text'] ?? '' ) ),
            ];
        }
        $limits = [];
        foreach ( [ 'max_drafting_rounds', 'max_calls', 'max_active_minutes' ] as $key ) {
            if ( isset( $request['limits'][ $key ] ) && is_numeric( $request['limits'][ $key ] ) ) {
                $limits[ $key ] = (int) $request['limits'][ $key ];
            }
        }
        $key_names = is_array( $request['key_names'] ?? null ) ? $request['key_names'] : [];
        return [
            'output_type'           => (string) ( $request['output_type'] ?? self::OUTPUT_TYPE ),
            'post_id'               => max( 0, (int) ( $request['post_id'] ?? 0 ) ),
            'date'                  => preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $request['date'] ?? '' ) ) ? (string) $request['date'] : gmdate( 'Y-m-d' ),
            'topic_key'             => sanitize_key( (string) ( $request['topic_key'] ?? '' ) ),
            'story_key'             => sanitize_key( (string) ( $request['story_key'] ?? '' ) ),
            'story_summary'         => is_scalar( $request['story_summary'] ?? null ) ? sanitize_textarea_field( (string) $request['story_summary'] ) : '',
            'key_names'             => [
                'el' => self::clean_string_list( $key_names['el'] ?? [] ),
                'en' => self::clean_string_list( $key_names['en'] ?? [] ),
                'tr' => self::clean_string_list( $key_names['tr'] ?? [] ),
            ],
            'matched_entities'      => self::clean_string_list( $request['matched_entities'] ?? [] ),
            'brief'                 => [
                'title'               => sanitize_text_field( (string) ( $brief['title'] ?? '' ) ),
                'angle'               => sanitize_text_field( (string) ( $brief['angle'] ?? '' ) ),
                'editor_instructions' => mb_substr( trim( sanitize_textarea_field( (string) ( $brief['editor_instructions'] ?? ( $request['editor_instructions'] ?? '' ) ) ) ), 0, 4000 ),
                'questions'           => array_values( array_map( 'sanitize_text_field', array_map( 'strval', (array) ( $brief['questions'] ?? [] ) ) ) ),
                'search_queries'      => self::clean_string_list( self::query_strings( $brief['search_queries'] ?? [] ) ),
                'memory_queries'      => array_values( array_map( 'sanitize_text_field', array_map( 'strval', (array) ( $brief['memory_queries'] ?? [] ) ) ) ),
            ],
            'evidence_pack'         => [
                'notes'   => (string) ( $pack['notes'] ?? '' ),
                'sources' => $pack_sources,
            ],
            'verified_sources'      => $sources,
            'limits'                => $limits,
            'settings'              => is_array( $request['settings'] ?? null ) ? $request['settings'] : [],
            'approver'              => max( 0, (int) ( $request['approver'] ?? 0 ) ),
            'mode'                  => sanitize_key( (string) ( $request['mode'] ?? 'preview' ) ),
            'current_draft_version' => $request['current_draft_version'] ?? null,
            'min_words'             => isset( $request['min_words'] ) && is_numeric( $request['min_words'] ) ? (int) $request['min_words'] : 450,
            'max_words'             => isset( $request['max_words'] ) && is_numeric( $request['max_words'] ) ? (int) $request['max_words'] : 900,
        ];
    }

    /**
     * Research-article profile adapter (#428 slice 2, #439): turn #411's topic
     * brief, evidence pack and verified source list into one engine work
     * request. Only answers the contract; it does not search or fetch again.
     *
     * @param string $date   Local date YYYY-MM-DD.
     * @param array  $topic  #411 topic brief (slug/topic_key, story_key, title, angle, queries).
     * @param array  $pack   #411 evidence pack from PressHub_AI_Research_Evidence::build().
     * @param int    $post_id Working draft post ID.
     * @param string $mode   preview|team|fallback.
     * @return array Normalized work request.
     */
    public static function work_request_from_evidence( string $date, array $topic, array $pack, int $post_id = 0, string $mode = 'team' ): array {
        $slug      = sanitize_title( (string) ( $topic['slug'] ?? ( $topic['topic_key'] ?? ( $pack['topic']['topic_key'] ?? '' ) ) ) );
        $story_key = sanitize_title( (string) ( $topic['story_key'] ?? ( $pack['topic']['story_key'] ?? '' ) ) );
        $title     = trim( (string) ( $topic['title'] ?? ( $pack['topic']['title'] ?? '' ) ) );
        $angle     = trim( (string) ( $topic['angle'] ?? ( $pack['topic']['angle'] ?? '' ) ) );
        $questions = $topic['key_questions'] ?? ( $topic['questions'] ?? [] );
        $queries   = self::query_strings( $topic['web_queries'] ?? ( $topic['search_queries'] ?? [] ) );
        $memory    = $topic['hindsight_queries'] ?? ( $topic['memory_queries'] ?? [] );

        $pack_by_ref = [];
        foreach ( (array) ( $pack['sources'] ?? [] ) as $source ) {
            if ( ! is_array( $source ) ) {
                continue;
            }
            $ref = sanitize_key( (string) ( $source['ref'] ?? ( $source['id'] ?? '' ) ) );
            if ( '' !== $ref ) {
                $pack_by_ref[ $ref ] = $source;
            }
        }
        $verified      = [];
        $seen_ids      = [];
        $verified_refs = [];
        foreach ( (array) ( $pack['verified_sources'] ?? [] ) as $verified_source ) {
            if ( ! is_array( $verified_source ) ) {
                continue;
            }
            $url = trim( (string) ( $verified_source['url'] ?? '' ) );
            if ( '' === $url ) {
                continue;
            }
            $ref = sanitize_key( (string) ( $verified_source['ref'] ?? ( $verified_source['id'] ?? '' ) ) );
            if ( '' === $ref ) {
                $ref = 's' . ( count( $verified ) + 1 );
            }
            $base        = $ref;
            $full        = $pack_by_ref[ $base ] ?? [];
            $source_type = sanitize_key( (string) ( $verified_source['source_type'] ?? '' ) );
            if ( '' === $source_type ) {
                $source_type = sanitize_key( (string) ( $full['source_type'] ?? '' ) );
            }
            if ( ! class_exists( 'PressHub_AI_Research_Evidence' ) || ! PressHub_AI_Research_Evidence::is_citable_source_type( $source_type ) ) {
                continue;
            }
            $n = 2;
            while ( isset( $seen_ids[ $ref ] ) ) {
                $ref = $base . $n;
                $n++;
            }
            $seen_ids[ $ref ]       = true;
            $verified_refs[ $base ] = true;
            $title = sanitize_text_field( (string) ( $verified_source['title'] ?? ( $full['title'] ?? '' ) ) );
            $publisher = self::verified_publisher( $source_type, $verified_source, $full, $title );
            $verified[]             = [
                'id'          => $ref,
                'title'       => $title,
                'url'         => esc_url_raw( $url ),
                'publisher'   => $publisher,
                'date'        => sanitize_text_field( (string) ( $verified_source['date'] ?? ( $full['date'] ?? '' ) ) ),
                'language'    => sanitize_key( (string) ( $verified_source['language'] ?? ( $full['language'] ?? '' ) ) ),
                'type'        => sanitize_key( (string) ( $verified_source['kind'] ?? ( $full['kind'] ?? 'fetched_page' ) ) ),
                'source_type' => $source_type,
                'text'        => (string) ( $full['content'] ?? ( $full['text'] ?? '' ) ),
            ];
        }
        $internal_sources = [];
        foreach ( (array) ( $pack['sources'] ?? [] ) as $source ) {
            if ( ! is_array( $source ) ) {
                continue;
            }
            $ref = sanitize_key( (string) ( $source['ref'] ?? $source['id'] ?? '' ) );
            if ( '' !== $ref && isset( $verified_refs[ $ref ] ) ) {
                continue; // citable sources are already in verified_sources.
            }
            $internal_sources[] = [
                'id'      => $ref,
                'title'   => sanitize_text_field( (string) ( $source['title'] ?? '' ) ),
                'url'     => '',
                'kind'    => sanitize_key( (string) ( $source['kind'] ?? $source['source_type'] ?? '' ) ),
                'content' => (string) ( $source['content'] ?? ( $source['text'] ?? '' ) ),
            ];
        }
        $notes = [];
        if ( ! empty( $pack['memory']['enabled'] ) ) {
            $notes[] = 'Long-term memory recall included: ' . (int) ( $pack['memory']['count'] ?? 0 ) . ' items.';
        }
        if ( ! empty( $pack['cuts'] ) ) {
            $notes[] = 'Evidence cuts recorded: ' . count( (array) $pack['cuts'] ) . '.';
        }
        return self::normalize( [
            'post_id'          => max( 0, $post_id ),
            'date'             => $date,
            'topic_key'        => $slug,
            'story_key'        => $story_key,
            'story_summary'    => (string) ( $topic['story_summary'] ?? '' ),
            'key_names'        => is_array( $topic['key_names'] ?? null ) ? $topic['key_names'] : [],
            'matched_entities' => is_array( $topic['matched_entities'] ?? null ) ? $topic['matched_entities'] : [],
            'brief'            => [
                'title'               => $title,
                'angle'               => $angle,
                'editor_instructions' => trim( (string) ( $topic['editor_instructions'] ?? '' ) ),
                'questions'           => (array) $questions,
                'search_queries'      => (array) $queries,
                'memory_queries'      => (array) $memory,
            ],
            'evidence_pack'    => [
                'notes'   => implode( ' ', $notes ),
                'sources' => $internal_sources,
            ],
            'verified_sources' => $verified,
            'limits'           => [],
            'settings'         => [],
            'approver'         => 0,
            'mode'             => in_array( $mode, [ 'preview', 'team', 'fallback', 'single' ], true ) ? $mode : 'team',
            'current_draft_version' => null,
            'min_words'        => PressHub_AI_Settings_Storage::get_research_articles_min_words(),
            'max_words'        => PressHub_AI_Settings_Storage::get_research_articles_max_words(),
        ] );
    }

    /** Work key (date + topic) used in generation records and preview records. */
    public static function work_key( array $request ): string {
        return (string) ( $request['date'] ?? '' ) . ':' . (string) ( $request['topic_key'] ?? '' );
    }

    /** Verified source map keyed by source id (only approved citable types). */
    public static function sources_by_id( array $request ): array {
        $out = [];
        foreach ( (array) ( $request['verified_sources'] ?? [] ) as $source ) {
            if ( is_array( $source ) && ! empty( $source['id'] ) && self::is_citable_verified_source( $source ) ) {
                $out[ (string) $source['id'] ] = $source;
            }
        }
        return $out;
    }

    /** Whether a verified_sources entry is allowed to be cited or linked (fail-closed). */
    private static function is_citable_verified_source( array $source ): bool {
        $url = trim( (string) ( $source['url'] ?? '' ) );
        if ( '' === $url ) {
            return false;
        }
        $source_type = sanitize_key( (string) ( $source['source_type'] ?? '' ) );
        return class_exists( 'PressHub_AI_Research_Evidence' ) && PressHub_AI_Research_Evidence::is_citable_source_type( $source_type );
    }

    /** Citation publisher/label of a verified source (#463): PressHub, @account (platform), ... */
    private static function verified_publisher( string $source_type, array $verified_source, array $full, string $title ): string {
        if ( 'archive' === $source_type ) {
            return 'PressHub';
        }
        if ( 'social_post' === $source_type ) {
            return '';
        }
        $publisher = trim( (string) ( $verified_source['publisher'] ?? ( $full['publisher'] ?? '' ) ) );
        if ( '' === $publisher ) {
            $publisher = trim( (string) ( $verified_source['source_type'] ?? ( $full['source_type'] ?? $source_type ) ) );
        }
        return sanitize_text_field( $publisher );
    }

    /**
     * Whether a verified source is an outside web source. Own articles, social
     * posts and memory never count toward the required two outside sources.
     */
    public static function is_external_web_source( array $source ): bool {
        $source_type = sanitize_key( (string) ( $source['source_type'] ?? '' ) );
        if ( '' !== $source_type && 'web_search' !== $source_type ) {
            return false;
        }
        $kind = sanitize_key( (string) ( $source['kind'] ?? '' ) );
        $type = sanitize_key( (string) ( $source['type'] ?? '' ) );
        return 'web' === $kind || 'web' === $type || 'web_search' === $source_type;
    }

    /**
     * Drop any source_id not on the verified source list and record each drop
     * as a cut (G1).
     *
     * @param string[] $source_ids Raw cited source IDs.
     * @param array    $request    Normalized work request.
     * @param string   $action     Action name for PressHub_AI_Knowledge_Cuts.
     * @return string[] Verified source IDs only.
     */
    public static function drop_unverified_source_ids( array $source_ids, array $request, string $action = 'research_article' ): array {
        $sources = self::sources_by_id( $request );
        $kept    = [];
        foreach ( $source_ids as $id ) {
            $id = sanitize_key( (string) $id );
            if ( '' === $id ) {
                continue;
            }
            if ( ! isset( $sources[ $id ] ) ) {
                if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                    PressHub_AI_Knowledge_Cuts::note_material( $action, 'unverified source_id dropped: ' . $id, 'no_room', 0, 1 );
                }
                continue;
            }
            $kept[ $id ] = true;
        }
        return array_keys( $kept );
    }

    /**
     * G2: Editor instructions/plan may not introduce figures/numbers or quotes
     * absent from the evidence, brief, draft, or human editor guidance.
     */
    public static function check_editor_instructions( array $parsed, array $request, array $state = [] ): array {
        $texts = [];
        foreach ( [ 'instructions', 'plan', 'reason' ] as $field ) {
            if ( isset( $parsed[ $field ] ) && is_scalar( $parsed[ $field ] ) && '' !== trim( (string) $parsed[ $field ] ) ) {
                $texts[] = trim( (string) $parsed[ $field ] );
            }
        }
        if ( empty( $texts ) ) {
            return [ 'passed' => true, 'reason' => '' ];
        }
        $combined = implode( "\n", $texts );

        $corpus_parts = [];
        $source_texts = [];
        foreach ( (array) ( $request['verified_sources'] ?? [] ) as $s ) {
            if ( is_array( $s ) ) {
                $t = (string) ( $s['title'] ?? '' ) . ' ' . (string) ( $s['text'] ?? '' );
                $corpus_parts[] = $t;
                $source_texts[] = $t;
            }
        }
        foreach ( (array) ( $request['evidence_pack']['sources'] ?? [] ) as $ps ) {
            if ( is_array( $ps ) ) {
                $t = (string) ( $ps['title'] ?? '' ) . ' ' . (string) ( $ps['content'] ?? ( $ps['text'] ?? '' ) );
                $corpus_parts[] = $t;
                $source_texts[] = $t;
            }
        }
        $brief = is_array( $request['brief'] ?? null ) ? $request['brief'] : [];
        $corpus_parts[] = (string) ( $brief['title'] ?? '' );
        $corpus_parts[] = (string) ( $brief['angle'] ?? '' );
        $corpus_parts[] = implode( ' ', (array) ( $brief['questions'] ?? [] ) );
        if ( ! empty( $state['draft'] ) && is_array( $state['draft'] ) ) {
            $corpus_parts[] = (string) ( $state['draft']['headline'] ?? '' );
            $corpus_parts[] = (string) ( $state['draft']['summary'] ?? '' );
            $corpus_parts[] = (string) ( $state['draft']['body'] ?? '' );
        }
        if ( ! empty( $state['approval_comments'] ) ) {
            $corpus_parts[] = (string) $state['approval_comments'];
        }
        if ( ! empty( $state['human_answers'] ) && is_array( $state['human_answers'] ) ) {
            foreach ( $state['human_answers'] as $ans ) {
                if ( is_array( $ans ) ) {
                    $corpus_parts[] = (string) ( $ans['question'] ?? '' ) . ' ' . (string) ( $ans['answer'] ?? '' );
                }
            }
        }
        $corpus = implode( "\n", $corpus_parts );

        if ( preg_match_all( '/«([^»]+)»/u', $combined, $qm ) ) {
            $source_blob = implode( "\n", $source_texts );
            foreach ( $qm[1] as $quote ) {
                $quote = trim( (string) $quote );
                if ( '' !== $quote && false === strpos( $source_blob, $quote ) ) {
                    return [ 'passed' => false, 'reason' => 'Editor instructions include an unverified quote: «' . $quote . '»' ];
                }
            }
        }

        $allowed_nums = [
            (string) ( $request['min_words'] ?? self::MIN_WORDS ),
            (string) ( $request['max_words'] ?? self::MAX_WORDS ),
            '90',
        ];
        if ( preg_match_all( '/(?:[€$£]\s*\d+(?:[.,]\d+)?|\d+(?:[.,]\d+)?\s*[€$£%]|\b\d{2,}(?:[.,]\d+)?\b)/u', $combined, $nm ) ) {
            foreach ( $nm[0] as $token ) {
                $digits = preg_replace( '/[^0-9.,]/', '', (string) $token );
                if ( '' === $digits || in_array( $digits, $allowed_nums, true ) ) {
                    continue;
                }
                if ( false === strpos( $corpus, $digits ) ) {
                    return [ 'passed' => false, 'reason' => 'Editor instructions introduce a figure not found in the evidence: ' . trim( (string) $token ) ];
                }
            }
        }
        if ( class_exists( 'PressHub_AI_Research_Story_Scope' ) ) {
            $inst_only = [];
            foreach ( [ 'instructions', 'plan' ] as $field ) {
                if ( isset( $parsed[ $field ] ) && is_scalar( $parsed[ $field ] ) && '' !== trim( (string) $parsed[ $field ] ) ) {
                    $inst_only[] = trim( (string) $parsed[ $field ] );
                }
            }
            $inst_entities   = $inst_only ? PressHub_AI_Research_Story_Scope::named_entities( implode( "\n", $inst_only ) ) : [];
            $corpus_entities = PressHub_AI_Research_Story_Scope::named_entities( $corpus );
            $folded_corpus   = PressHub_AI_Research_Story_Scope::fold( $corpus );
            foreach ( $inst_entities as $entity ) {
                $elen = function_exists( 'mb_strlen' ) ? mb_strlen( $entity, 'UTF-8' ) : strlen( $entity );
                if ( $elen < 3 || in_array( $entity, [ 'πλανο', 'γωνια', 'πηγες', 'αρθρο' ], true ) ) {
                    continue;
                }
                if ( false !== strpos( $folded_corpus, $entity ) ) {
                    continue;
                }
                $known = false;
                foreach ( $corpus_entities as $ce ) {
                    if ( PressHub_AI_Research_Story_Scope::tokens_match( $entity, $ce ) ) {
                        $known = true;
                        break;
                    }
                }
                if ( ! $known ) {
                    return [ 'passed' => false, 'reason' => 'Editor instructions introduce an ungrounded name or claim not found in the evidence: ' . $entity ];
                }
            }
        }
        return [ 'passed' => true, 'reason' => '' ];
    }

    // ------------------------------------------------------------------
    // Final code checks (each returns [ 'passed' => bool, 'reason' => string ]).
    // ------------------------------------------------------------------

    /** Draft exists and has the required article parts. */
    public static function check_draft( $draft ): array {
        if ( ! is_array( $draft ) ) {
            return [ 'passed' => false, 'reason' => 'No draft exists.' ];
        }
        foreach ( [ 'headline', 'summary', 'body' ] as $field ) {
            if ( ! isset( $draft[ $field ] ) || '' === trim( (string) $draft[ $field ] ) ) {
                return [ 'passed' => false, 'reason' => 'The draft has no ' . $field . '.' ];
            }
        }
        return [ 'passed' => true, 'reason' => '' ];
    }

    /** Every inline link must be an http(s) URL in the verified source list. */
    public static function check_links( $draft, array $request ): array {
        $body = is_array( $draft ) ? (string) ( $draft['body'] ?? '' ) : '';
        $urls = self::verified_urls( $request );
        $hrefs = self::extract_links( $body );
        foreach ( $hrefs as $href ) {
            $href = trim( html_entity_decode( $href, ENT_QUOTES, 'UTF-8' ) );
            if ( '' === $href || '#' === $href[0] ) {
                continue;
            }
            if ( ! preg_match( '#^https?://#i', $href ) ) {
                return [ 'passed' => false, 'reason' => 'The draft contains a link that is not an http(s) address: ' . $href ];
            }
            if ( ! in_array( self::norm_url( $href ), $urls, true ) ) {
                return [ 'passed' => false, 'reason' => 'The draft links to a URL outside the verified source list: ' . $href ];
            }
        }
        return [ 'passed' => true, 'reason' => '' ];
    }

    /** Reporting verbs that attribute a «…» span to a speaker (folded forms). */
    const QUOTE_REPORTING_VERBS = [
        'δηλωσε', 'δηλωσαν', 'δηλωνει', 'δηλωνουν',
        'ειπε', 'ειπαν', 'λεει', 'λενε',
        'ανεφερε', 'ανεφεραν', 'αναφερει', 'αναφερουν',
        'τονισε', 'τονισαν', 'τονιζει', 'τονιζουν',
        'σημειωσε', 'σημειωσαν', 'σημειωνει', 'σημειωνουν',
        'προσθεσε', 'προσθεσαν', 'προσθετει', 'προσθετουν',
        'υποστηριξε', 'υποστηριξαν', 'υποστηριζει', 'υποστηριζουν',
        'υπογραμμισε', 'υπογραμμισαν', 'υπογραμμιζει', 'υπογραμμιζουν',
        'επισημανε', 'επισημαναν', 'επισημαινει', 'επισημαινουν',
        'απαντησε', 'απαντησαν', 'απαντα', 'απαντουν',
        'εξηγησε', 'εξηγησαν', 'εξηγει', 'εξηγουν',
        'σχολιασε', 'σχολιασαν', 'σχολιαζει', 'σχολιαζουν',
        'κατεληξε', 'κατεληξαν', 'ξεκαθαρισε', 'ξεκαθαρισαν',
        'διαβεβαιωσε', 'διαβεβαιωσαν', 'προειδοποιησε', 'προειδοποιησαν',
        'ανακοινωσε', 'ανακοινωσαν', 'ανακοινωνει', 'ανακοινωνουν',
        'γραφει', 'γραφουν', 'εγραψε', 'εγραψαν',
        'διατυπωσε', 'διατυπωσαν',
    ];

    /** Folded vague/generic words or stems (>= 4 chars) that do not name a speaker or document (#531). */
    const VAGUE_ATTRIBUTION_WORDS = [
        'πηγη', 'πηγησ', 'πηγεσ', 'πηγων',
        'κυκλοι', 'κυκλουσ', 'κυκλων',
        'πληροφορι', 'δημοσιευμ',
        'κατοικ', 'πολιτεσ', 'πολιτων', 'εμπορ', 'ανθρωπ',
        'φορεασ', 'φορεισ', 'φορεων',
        'παραγοντ', 'αξιωματουχ', 'αρμοδι', 'ειδικ', 'παρατηρητ', 'αναλυτ', 'επικριτ',
        'εργαζομεν', 'μελη', 'μελων', 'ομαδα', 'ομαδεσ', 'ομαδων',
        'μεσα', 'μεσων', 'μμε', 'τυποσ', 'τυπου', 'ενημερωσ', 'δημοσιογραφ',
        'ιδιοσ', 'ιδια', 'εξησ', 'ακολουθωσ', 'παρακατω', 'συμφωνα', 'σχετικα',
        'επισησ', 'χθεσ', 'σημερα', 'αυριο', 'οπωσ', 'ενω', 'λεγεται', 'εκτιμαται',
    ];

    /** Folded prepositions/adjunct starters that end a speaker/document phrase (#531). */
    const ATTRIBUTION_ADJUNCT_STARTERS = [
        'απο', 'σε', 'στη', 'στην', 'στο', 'στον', 'στις', 'στους', 'στα',
        'κατα', 'μετα', 'πριν', 'για', 'με', 'ως', 'προς', 'ενω', 'οταν',
        'χθεσ', 'σημερα', 'αυριο', 'επειδη', 'καθως',
    ];

    /** Folded generic document nouns/stems that require an issuing body/name (#531). */
    const GENERIC_DOCUMENT_WORDS = [
        'ανακοινωσ', 'εκθεσ', 'δηλωσ', 'δελτι', 'τυπου', 'αποφασ', 'επιστολ',
        'αναφορ', 'μελετ', 'ερευν', 'κειμεν', 'εγγραφ', 'καταγγελι', 'μηνυμ',
    ];

    /**
     * Every «…» span that reads as a quotation (attributed to a speaker by a
     * reporting verb or introduced by a colon) must appear word-for-word in a
     * verified source text, name a speaker or document in its sentence, and
     * match the source where the quote was found (#531). House-style terms in
     * «…» (for example «κυβέρνηση», «εκλογική», «αντιπροεδρία της κυβέρνησης»)
     * are not quotations and are not checked (#519).
     */
    public static function check_quotes( $draft, array $request ): array {
        if ( ! is_array( $draft ) ) {
            return [ 'passed' => true, 'reason' => '' ];
        }
        $plain = wp_strip_all_tags( (string) ( $draft['body'] ?? '' ) );
        if ( ! preg_match_all( '/«([^»]+)»/u', $plain, $matches, PREG_OFFSET_CAPTURE ) ) {
            return [ 'passed' => true, 'reason' => '' ];
        }
        $sources = (array) ( $request['verified_sources'] ?? [] );
        foreach ( (array) ( $request['evidence_pack']['sources'] ?? [] ) as $pack_source ) {
            if ( is_array( $pack_source ) ) {
                $sources[] = [
                    'text'      => (string) ( $pack_source['content'] ?? $pack_source['text'] ?? '' ),
                    'title'     => (string) ( $pack_source['title'] ?? '' ),
                    'publisher' => (string) ( $pack_source['publisher'] ?? '' ),
                ];
            }
        }
        $warnings = [];
        foreach ( $matches[0] as $i => $full ) {
            $quote = trim( (string) $matches[1][ $i ][0] );
            if ( '' === $quote ) {
                continue;
            }
            $start = (int) $full[1];
            $len   = strlen( (string) $full[0] );
            $parts = self::quote_sentence_parts( $plain, $start, $len );
            $side  = self::quote_attribution_side( $parts['prefix'], $parts['suffix'] );
            if ( '' === $side ) {
                continue;
            }
            $matched_sources = [];
            foreach ( $sources as $source ) {
                $text = (string) ( $source['text'] ?? '' );
                if ( '' !== $text && false !== strpos( $text, $quote ) ) {
                    $matched_sources[] = $source;
                }
            }
            if ( empty( $matched_sources ) ) {
                $warnings[] = 'A quoted passage does not match any verified source word-for-word: «' . $quote . '»';
                continue;
            }
            $clause = 'suffix' === $side ? $parts['suffix'] : $parts['prefix'];
            $tokens = self::attribution_tokens( $clause, $side );
            if ( empty( $tokens ) ) {
                $warnings[] = 'A quoted passage has no named speaker or document: «' . $quote . '»';
                continue;
            }
            if ( ! self::attribution_matches_sources( $tokens, $matched_sources ) ) {
                $warnings[] = 'The named speaker or document for a quoted passage does not appear in the matching source: «' . $quote . '»';
            }
        }
        return [ 'passed' => true, 'reason' => '', 'warnings' => $warnings ];
    }

    /** Extract prefix and suffix around a «…» span within the same sentence. */
    private static function quote_sentence_parts( string $plain, int $start, int $len ): array {
        $before     = substr( $plain, 0, $start );
        $after      = substr( $plain, $start + $len );
        $sent_start = 0;
        if ( preg_match_all( '/[.!?;·\n]/u', $before, $mm, PREG_OFFSET_CAPTURE ) && ! empty( $mm[0] ) ) {
            $last       = end( $mm[0] );
            $sent_start = (int) $last[1] + strlen( (string) $last[0] );
        }
        $sent_end = strlen( $plain );
        if ( preg_match( '/[.!?;·\n]/u', $after, $m2, PREG_OFFSET_CAPTURE ) ) {
            $sent_end = $start + $len + (int) $m2[0][1];
        }
        return [
            'prefix' => substr( $plain, $sent_start, $start - $sent_start ),
            'suffix' => substr( $plain, $start + $len, $sent_end - ( $start + $len ) ),
        ];
    }

    /** Return 'prefix', 'suffix', or '' when the «…» span is not a quotation. */
    private static function quote_attribution_side( string $prefix, string $suffix ): string {
        // An introducing colon: δήλωσε: «…» / τα εξής: «…».
        if ( 1 === preg_match( '/:\s*$/u', $prefix ) ) {
            return 'prefix';
        }
        // A reporting verb just before the span (allowing a short adverb or
        // complementiser, never an article/preposition: «κυβέρνηση»).
        $tokens = class_exists( 'PressHub_AI_Research_Story_Scope' )
            ? PressHub_AI_Research_Story_Scope::tokens( $prefix )
            : array_values( array_filter( explode( ' ', function_exists( 'mb_strtolower' ) ? mb_strtolower( $prefix, 'UTF-8' ) : strtolower( $prefix ) ), 'strlen' ) );
        $stopwords = class_exists( 'PressHub_AI_Research_Story_Scope' ) ? PressHub_AI_Research_Story_Scope::STOPWORDS : [];
        $checked   = 0;
        for ( $i = count( $tokens ) - 1; $i >= 0 && $checked < 3; $i--, $checked++ ) {
            $token = (string) $tokens[ $i ];
            if ( in_array( $token, self::QUOTE_REPORTING_VERBS, true ) ) {
                return 'prefix';
            }
            if ( in_array( $token, [ 'οτι', 'πως', 'να' ], true ) ) {
                continue;
            }
            if ( in_array( $token, $stopwords, true ) ) {
                break;
            }
        }
        // A reporting verb right after the span: «…», δήλωσε ο υπουργός.
        if ( preg_match( '/^\s*[,;—–-]\s*([\p{L}]+)/u', $suffix, $sm ) ) {
            $word = class_exists( 'PressHub_AI_Research_Story_Scope' )
                ? PressHub_AI_Research_Story_Scope::fold( (string) $sm[1] )
                : ( function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $sm[1], 'UTF-8' ) : strtolower( (string) $sm[1] ) );
            if ( in_array( $word, self::QUOTE_REPORTING_VERBS, true ) ) {
                return 'suffix';
            }
        }
        return '';
    }

    /** Identifying speaker/document tokens in an attribution clause (#531). */
    private static function attribution_tokens( string $clause, string $side = 'prefix' ): array {
        $folded = class_exists( 'PressHub_AI_Research_Story_Scope' )
            ? PressHub_AI_Research_Story_Scope::fold( $clause )
            : trim( (string) preg_replace( '/\s+/u', ' ', function_exists( 'mb_strtolower' ) ? mb_strtolower( $clause, 'UTF-8' ) : strtolower( $clause ) ) );
        if ( '' === $folded ) {
            return [];
        }
        $raw_tokens = array_values( array_filter( explode( ' ', $folded ), 'strlen' ) );
        if ( 'prefix' === $side ) {
            $last_verb = -1;
            foreach ( $raw_tokens as $idx => $tok ) {
                if ( in_array( $tok, self::QUOTE_REPORTING_VERBS, true ) ) {
                    $last_verb = $idx;
                }
            }
            if ( $last_verb >= 0 ) {
                $raw_tokens = array_slice( $raw_tokens, 0, $last_verb );
            }
        }
        $stopwords     = class_exists( 'PressHub_AI_Research_Story_Scope' ) ? PressHub_AI_Research_Story_Scope::STOPWORDS : [];
        $out           = [];
        $skip_next_obj = false;
        $saw_symfona   = false;
        foreach ( $raw_tokens as $token ) {
            if ( 'συμφωνα' === $token ) {
                $saw_symfona = true;
                continue;
            }
            if ( $skip_next_obj ) {
                if ( in_array( $token, $stopwords, true ) ) {
                    continue;
                }
                $skip_next_obj = false;
                continue;
            }
            if ( empty( $out ) && ! ( $saw_symfona && 'με' === $token ) && in_array( $token, self::ATTRIBUTION_ADJUNCT_STARTERS, true ) ) {
                $skip_next_obj = true;
                continue;
            }
            if ( ! empty( $out ) && in_array( $token, self::ATTRIBUTION_ADJUNCT_STARTERS, true ) ) {
                break;
            }
            if ( in_array( $token, $stopwords, true ) || in_array( $token, self::QUOTE_REPORTING_VERBS, true ) || self::token_matches_list( $token, self::VAGUE_ATTRIBUTION_WORDS ) ) {
                continue;
            }
            $len = function_exists( 'mb_strlen' ) ? mb_strlen( $token, 'UTF-8' ) : strlen( $token );
            if ( $len < 3 ) {
                continue;
            }
            $out[] = $token;
        }
        $named = [];
        foreach ( array_unique( $out ) as $token ) {
            if ( ! self::token_matches_list( $token, self::GENERIC_DOCUMENT_WORDS ) ) {
                $named[] = $token;
            }
        }
        return $named;
    }

    /** Whether $token matches an entry in $list (exact, or prefix match for >= 5-char stems) (#531). */
    private static function token_matches_list( string $token, array $list ): bool {
        foreach ( $list as $entry ) {
            if ( $token === $entry ) {
                return true;
            }
            $elen = function_exists( 'mb_strlen' ) ? mb_strlen( $entry, 'UTF-8' ) : strlen( $entry );
            if ( $elen >= 5 && 0 === strpos( $token, $entry ) ) {
                return true;
            }
        }
        return false;
    }

    /** Whether every identifying speaker/document token appears in the same matching source (#531). */
    private static function attribution_matches_sources( array $tokens, array $matched_sources ): bool {
        if ( empty( $tokens ) ) {
            return false;
        }
        foreach ( $matched_sources as $source ) {
            $haystack = trim(
                (string) ( $source['text'] ?? '' ) . ' '
                . (string) ( $source['title'] ?? '' ) . ' '
                . (string) ( $source['publisher'] ?? '' )
            );
            $folded = class_exists( 'PressHub_AI_Research_Story_Scope' )
                ? PressHub_AI_Research_Story_Scope::fold( $haystack )
                : ( function_exists( 'mb_strtolower' ) ? mb_strtolower( $haystack, 'UTF-8' ) : strtolower( $haystack ) );
            if ( '' === $folded ) {
                continue;
            }
            $all_matched = true;
            foreach ( $tokens as $token ) {
                $matched = class_exists( 'PressHub_AI_Research_Story_Scope' )
                    ? PressHub_AI_Research_Story_Scope::token_in_folded( $token, $folded )
                    : ( false !== strpos( $folded, $token ) );
                if ( ! $matched ) {
                    $all_matched = false;
                    break;
                }
            }
            if ( $all_matched ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Πηγές consistency and construction. Code builds Πηγές from the cited
     * verified sources; the Writer must leave Πηγές to code. The number of
     * outside sources is an editorial principle (no hard floor): every cited
     * source must be on the verified list and Πηγές is code-built, but fewer
     * than two outside sources do not stop the article.
     *
     * @return array{0:array,1:string,2:string[]} [ check, piges_html, cited_ids ].
     */
    /**
     * Strip any Writer-generated Πηγές section (HTML heading + list or Markdown
     * heading + list) so code can rebuild the verified Πηγές block without a
     * hard failure.
     *
     * @return array{0:string,1:bool} [ cleaned_body, whether_anything_was_stripped ].
     */
    public static function strip_writer_piges( string $body ): array {
        $cleaned = preg_replace(
            '/<h([1-4])\b[^>]*>\s*Πηγές\s*<\/h\1>(?:\s*(?:<ul\b[^>]*>.*?<\/ul>|<ol\b[^>]*>.*?<\/ol>))?/isu',
            '',
            $body
        );
        $cleaned = is_string( $cleaned ) ? $cleaned : $body;
        $cleaned = preg_replace(
            '/(?:^|\n)\s*#{1,4}\s*Πηγές[ \t]*(?:\n(?:[ \t]*(?:[-*+]|\d+\.)[ \t]+[^\n]*(?:\n|$))*)?/u',
            "\n",
            $cleaned
        );
        $cleaned = is_string( $cleaned ) ? $cleaned : $body;
        $trimmed = trim( $cleaned );
        return [ $trimmed, $trimmed !== trim( $body ) ];
    }

    public static function build_piges( $draft, array $request ): array {
        if ( ! is_array( $draft ) ) {
            return [ [ 'passed' => false, 'reason' => 'No draft to build Πηγές from.' ], '', [] ];
        }
        $sources  = self::sources_by_id( $request );
        $warnings = [];
        list( $body, $stripped_piges ) = self::strip_writer_piges( (string) ( $draft['body'] ?? '' ) );
        if ( $stripped_piges ) {
            $warnings[] = 'A Writer-generated Πηγές section was stripped so code could rebuild the verified Πηγές list.';
        }
        $ids = [];
        foreach ( (array) ( $draft['source_ids'] ?? [] ) as $id ) {
            $id = sanitize_key( (string) $id );
            if ( '' === $id ) {
                continue;
            }
            if ( ! isset( $sources[ $id ] ) ) {
                if ( class_exists( 'PressHub_AI_Knowledge_Cuts' ) ) {
                    PressHub_AI_Knowledge_Cuts::note_material( 'research_article', 'unverified source_id dropped: ' . $id, 'no_room', 0, 1 );
                }
                return [ [ 'passed' => false, 'reason' => 'The draft cites a source that is not on the verified source list: ' . $id ], '', [] ];
            }
            $ids[ $id ] = true;
        }
        foreach ( self::extract_links( $body ) as $href ) {
            $norm = self::norm_url( html_entity_decode( $href, ENT_QUOTES, 'UTF-8' ) );
            foreach ( $sources as $id => $source ) {
                if ( '' !== (string) ( $source['url'] ?? '' ) && self::norm_url( (string) $source['url'] ) === $norm ) {
                    $ids[ $id ] = true;
                }
            }
        }
        $supported_langs = class_exists( 'PressHub_AI_Web_Search' )
            ? PressHub_AI_Web_Search::supported_languages()
            : array_values( array_unique( array_merge( PressHub_AI_Settings_Storage::research_search_languages(), PressHub_AI_Settings_Storage::research_extra_search_languages() ) ) );
        $required_langs = [];
        $cited_langs    = [];
        foreach ( $sources as $sid => $source ) {
            $lang = sanitize_key( (string) ( $source['language'] ?? '' ) );
            if ( '' !== $lang && 'unknown' !== $lang && in_array( $lang, $supported_langs, true ) ) {
                $required_langs[ $lang ] = true;
                if ( ! empty( $ids[ $sid ] ) ) {
                    $cited_langs[ $lang ] = true;
                }
            }
        }
        $missing_langs = array_values( array_diff( array_keys( $required_langs ), array_keys( $cited_langs ) ) );
        if ( $missing_langs ) {
            // #527: citing each source language is a warning now, never a stop.
            $warnings[] = sprintf(
                'The draft cites no verified source in each language it was given: missing %s. The article continues with this warning.',
                implode( ', ', $missing_langs )
            );
        }
        // #554 slice 2: when the pack has a source above daily-news/archive tier,
        // citing only daily-news/archive sources is a visible guidance warning,
        // never a stop (soft checks stay guidance, #536 slice 3).
        if ( class_exists( 'PressHub_AI_Research_Evidence' ) && method_exists( 'PressHub_AI_Research_Evidence', 'source_tier' ) ) {
            $higher_available = false;
            $higher_cited     = false;
            foreach ( $sources as $sid => $source ) {
                $tier = PressHub_AI_Research_Evidence::source_tier( $source );
                if ( in_array( $tier, [ 'daily_news_outlet', 'archive' ], true ) ) {
                    continue;
                }
                $higher_available = true;
                if ( ! empty( $ids[ $sid ] ) ) {
                    $higher_cited = true;
                }
            }
            if ( $higher_available && ! $higher_cited ) {
                $warnings[] = 'The draft cites only daily-news or archive sources although the evidence pack includes a primary/official, academic, international or social source; cite at least one non-daily source when available. The article continues with this warning.';
            }
        }
        $html = '<h2>Πηγές</h2><ul>';
        foreach ( array_keys( $sources ) as $id ) {
            if ( empty( $ids[ $id ] ) ) {
                continue;
            }
            $source = $sources[ $id ];
            $label  = (string) ( $source['title'] ?? ( $source['url'] ?? $id ) );
            $meta   = array_filter( [ (string) ( $source['publisher'] ?? '' ), (string) ( $source['date'] ?? '' ) ], 'strlen' );
            $html  .= '<li><a href="' . esc_url( (string) ( $source['url'] ?? '' ) ) . '" rel="noopener">' . esc_html( $label ) . '</a>';
            if ( $meta ) {
                $html .= ' — ' . esc_html( implode( ', ', $meta ) );
            }
            $html .= '</li>';
        }
        $html .= '</ul>';
        return [ [ 'passed' => true, 'reason' => '', 'warnings' => $warnings ], $html, array_keys( $ids ) ];
    }

    /**
     * Remove unsafe web code from the draft body (script/style/iframe/object/
     * embed/form/link/meta plus event handlers), then apply wp_kses_post.
     *
     * @return array{0:string,1:bool} [ clean HTML, whether anything was removed ].
     */
    public static function filter_body( string $body ): array {
        $before = $body;
        $body   = preg_replace( '#<(script|style|iframe|object|embed|form|link|meta)\b[^>]*>.*?</\1>#is', '', $body ) ?? $body;
        $body   = preg_replace( '#<(script|style|iframe|object|embed|form|link|meta)\b[^>]*/?>#is', '', $body ) ?? $body;
        $body   = preg_replace( '/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $body ) ?? $body;
        $body   = preg_replace( '/javascript\s*:/i', '', $body ) ?? $body;
        if ( function_exists( 'wp_kses_post' ) ) {
            $body = wp_kses_post( $body );
        }
        return [ trim( (string) $body ), $body !== $before ];
    }

    /**
     * Word-count guidance (default 450–900 words). Length is an editorial
     * principle, never a hard stop: outside the range returns passed true with
     * a guidance warning the Orchestrator/principles review can weigh and note.
     */
    public static function check_length( $draft, array $request ): array {
        if ( ! is_array( $draft ) ) {
            return [ 'passed' => true, 'reason' => '', 'warnings' => [ 'No draft to measure for the word-count guidance.' ] ];
        }
        $min   = (int) ( $request['min_words'] ?? self::MIN_WORDS );
        $max   = (int) ( $request['max_words'] ?? self::MAX_WORDS );
        $text  = wp_strip_all_tags( (string) ( $draft['headline'] ?? '' ) . ' ' . (string) ( $draft['summary'] ?? '' ) . ' ' . (string) ( $draft['body'] ?? '' ) );
        $count = function_exists( 'mb_str_split' ) || class_exists( 'PressHub_AI_Context_Estimator' )
            ? (int) PressHub_AI_Context_Estimator::utf8_word_count( $text )
            : str_word_count( $text );
        if ( $count < $min || $count > $max ) {
            return [ 'passed' => true, 'reason' => '', 'warnings' => [ sprintf( 'The draft has %d words; the length guidance range is %d–%d words.', $count, $min, $max ) ] ];
        }
        return [ 'passed' => true, 'reason' => '', 'warnings' => [] ];
    }

    /**
     * One-story section guidance (#455 slice 1, #460): suggested defaults are
     * at least two sections, every heading on the story, every section citing a
     * verified source. These are editorial principles, never a hard stop:
     * outside the default the check returns passed true with guidance warnings.
     */
    public static function check_sections( $draft, array $request ): array {
        if ( ! is_array( $draft ) ) {
            return [ 'passed' => true, 'reason' => '', 'warnings' => [ 'No draft to check section guidance.' ] ];
        }
        $body     = (string) ( $draft['body'] ?? '' );
        $sections = self::extract_sections( $body );
        $count    = count( $sections );
        $warnings = [];
        if ( $count < 2 ) {
            $warnings[] = sprintf( 'The draft has %d section(s); the structure guidance suggests at least two sections with h2 or h3 subheadings.', $count );
        }
        $terms = self::story_scope_terms( $request );
        if ( empty( $terms ) ) {
            $warnings[] = 'The work request has no story content to compare with the section headings.';
            return [ 'passed' => true, 'reason' => '', 'warnings' => $warnings ];
        }
        $verified_urls = self::verified_urls( $request );
        foreach ( $sections as $section ) {
            $heading = trim( (string) ( $section['heading'] ?? '' ) );
            if ( '' === PressHub_AI_Research_Story_Scope::matched_term( $heading, $terms ) ) {
                $warnings[] = sprintf( 'Section heading "%s" does not mention the story (one-story guidance).', $heading );
            }
            $content = (string) ( $section['content'] ?? '' );
            $cited   = false;
            foreach ( self::extract_links( $content ) as $href ) {
                $norm = self::norm_url( html_entity_decode( $href, ENT_QUOTES, 'UTF-8' ) );
                if ( in_array( $norm, $verified_urls, true ) ) {
                    $cited = true;
                    break;
                }
            }
            if ( ! $cited && preg_match_all( '#https?://[^\s"\'<>]+#i', $content, $m ) ) {
                foreach ( $m[0] as $url ) {
                    $norm = self::norm_url( html_entity_decode( rtrim( (string) $url, '.,;:!?)' ), ENT_QUOTES, 'UTF-8' ) );
                    if ( in_array( $norm, $verified_urls, true ) ) {
                        $cited = true;
                        break;
                    }
                }
            }
            if ( ! $cited ) {
                $warnings[] = sprintf( 'Section "%s" cites no verified source (per-section citation guidance).', $heading );
            }
        }
        return [ 'passed' => true, 'reason' => '', 'warnings' => array_values( array_unique( $warnings ) ) ];
    }

    /**
     * Headline, summary and two-to-four subheadings guidance. Missing draft
     * parts are a hard technical check in check_draft(); subheading count is an
     * editorial principle and only adds a guidance warning.
     */
    public static function check_structure( $draft, array $request ): array {
        if ( ! is_array( $draft ) ) {
            return [ 'passed' => true, 'reason' => '', 'warnings' => [ 'No draft to check structure guidance.' ] ];
        }
        $warnings = [];
        if ( '' === trim( (string) ( $draft['headline'] ?? '' ) ) || '' === trim( (string) ( $draft['summary'] ?? '' ) ) ) {
            $warnings[] = 'The draft is missing a headline or summary (required draft part).';
        }
        $body = (string) ( $draft['body'] ?? '' );
        $subheadings = preg_match_all( '/<h[23]\b[^>]*>/i', $body ) + preg_match_all( '/^\s*#{2,3}\s+/m', $body );
        if ( $subheadings < 2 || $subheadings > 4 ) {
            $warnings[] = sprintf( 'The draft has %d subheadings; the structure guidance suggests two to four.', $subheadings );
        }
        return [ 'passed' => true, 'reason' => '', 'warnings' => $warnings ];
    }

    // ------------------------------------------------------------------
    // Helpers.
    // ------------------------------------------------------------------

    /** Query strings from a list of strings or query objects. @return array */
    private static function query_strings( $value ): array {
        $out = [];
        foreach ( (array) $value as $item ) {
            if ( is_array( $item ) ) {
                $q = isset( $item['query'] ) && is_scalar( $item['query'] ) ? (string) $item['query'] : '';
            } elseif ( is_scalar( $item ) ) {
                $q = (string) $item;
            } else {
                $q = '';
            }
            if ( '' !== trim( $q ) ) {
                $out[] = trim( $q );
            }
        }
        return $out;
    }

    /** @return string[] Cleaned non-empty text values. */
    private static function clean_string_list( $value ): array {
        $out = [];
        foreach ( (array) $value as $item ) {
            if ( ! is_scalar( $item ) ) {
                continue;
            }
            $item = sanitize_text_field( trim( (string) $item ) );
            if ( '' !== $item ) {
                $out[ $item ] = true;
            }
        }
        return array_keys( $out );
    }

    /** Story identity terms of a work request for the section check. @return string[] */
    private static function story_scope_terms( array $request ): array {
        $terms = [];
        $brief = is_array( $request['brief'] ?? null ) ? $request['brief'] : [];
        foreach ( [ 'title', 'angle' ] as $field ) {
            if ( isset( $brief[ $field ] ) && is_scalar( $brief[ $field ] ) && '' !== trim( (string) $brief[ $field ] ) ) {
                $terms[] = trim( (string) $brief[ $field ] );
            }
        }
        foreach ( (array) ( $brief['questions'] ?? [] ) as $question ) {
            if ( is_scalar( $question ) && '' !== trim( (string) $question ) ) {
                $terms[] = trim( (string) $question );
            }
        }
        if ( isset( $request['story_summary'] ) && is_scalar( $request['story_summary'] ) && '' !== trim( (string) $request['story_summary'] ) ) {
            $terms[] = trim( (string) $request['story_summary'] );
        }
        foreach ( (array) ( $request['key_names'] ?? [] ) as $names ) {
            foreach ( self::clean_string_list( $names ) as $name ) {
                $terms[] = $name;
            }
        }
        foreach ( self::clean_string_list( $request['matched_entities'] ?? [] ) as $entity ) {
            $terms[] = $entity;
        }
        return array_values( array_unique( array_filter( $terms, 'strlen' ) ) );
    }

    /**
     * Sections under <h2> or <h3> headings (or markdown ## / ### headings).
     * Each item is [ 'heading' => string, 'content' => string ].
     *
     * @return array<int,array{heading:string,content:string}>
     */
    private static function extract_sections( string $body ): array {
        $sections = [];
        if ( preg_match_all( '/<h[23]\b[^>]*>.*?<\/h[23]>/is', $body ) ) {
            $parts   = preg_split( '/(<h[23]\b[^>]*>.*?<\/h[23]>)/is', $body, -1, PREG_SPLIT_DELIM_CAPTURE );
            $current = null;
            foreach ( (array) $parts as $part ) {
                if ( preg_match( '/^<h[23]\b[^>]*>(.*?)<\/h[23]>$/is', (string) $part, $m ) ) {
                    if ( null !== $current ) {
                        $sections[] = $current;
                    }
                    $current = [ 'heading' => trim( wp_strip_all_tags( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) ) ), 'content' => '' ];
                } elseif ( null !== $current ) {
                    $current['content'] .= (string) $part;
                }
            }
            if ( null !== $current ) {
                $sections[] = $current;
            }
            return $sections;
        }
        $lines   = preg_split( '/\r\n|\r|\n/', $body ) ?: [];
        $current = null;
        foreach ( $lines as $line ) {
            if ( preg_match( '/^\s*#{2,3}\s+(.+)$/', (string) $line, $m ) ) {
                if ( null !== $current ) {
                    $sections[] = $current;
                }
                $current = [ 'heading' => trim( (string) $m[1] ), 'content' => '' ];
            } elseif ( null !== $current ) {
                $current['content'] .= (string) $line . "\n";
            }
        }
        if ( null !== $current ) {
            $sections[] = $current;
        }
        return $sections;
    }

    /**
     * Map of normalized verified URL => canonical verified URL (first wins,
     * only approved citable source types).
     *
     * @return array<string,string>
     */
    public static function verified_url_map( array $request ): array {
        $map = [];
        foreach ( (array) ( $request['verified_sources'] ?? [] ) as $source ) {
            if ( ! is_array( $source ) || ! self::is_citable_verified_source( $source ) ) {
                continue;
            }
            $url = trim( (string) ( $source['url'] ?? '' ) );
            if ( '' === $url ) {
                continue;
            }
            $key = self::norm_url( $url );
            if ( ! isset( $map[ $key ] ) ) {
                $map[ $key ] = $url;
            }
        }
        return $map;
    }

    /** Normalized verified URLs (only approved citable types). @return string[] */
    public static function verified_urls( array $request ): array {
        return array_keys( self::verified_url_map( $request ) );
    }

    /**
     * Canonicalize inline links against verified sources and optionally unwrap
     * unverified links to plain text.
     *
     * @return array{body:string,rewritten:array<int,array{from:string,to:string}>,unlinked:string[],unverified:string[]}
     */
    public static function repair_links( string $html, array $request, bool $unlink_unverified = false ): array {
        $url_map    = self::verified_url_map( $request );
        $rewritten  = [];
        $unlinked   = [];
        $unverified = [];
        $repaired   = preg_replace_callback(
            '/<a\b([^>]*)>(.*?)<\/a>/isu',
            static function ( array $m ) use ( $url_map, $unlink_unverified, &$rewritten, &$unlinked, &$unverified ): string {
                $attrs = (string) $m[1];
                $inner = (string) $m[2];
                if ( ! preg_match( '/\bhref\s*=\s*(["\'])(.*?)\1/is', $attrs, $hm ) ) {
                    return $m[0];
                }
                $decoded = trim( html_entity_decode( (string) $hm[2], ENT_QUOTES, 'UTF-8' ) );
                if ( '' === $decoded || '#' === $decoded[0] ) {
                    return $m[0];
                }
                if ( preg_match( '#^https?://#i', $decoded ) ) {
                    $key = self::norm_url( $decoded );
                    if ( isset( $url_map[ $key ] ) ) {
                        $canonical = $url_map[ $key ];
                        if ( $decoded !== $canonical ) {
                            $safe_canonical = function_exists( 'esc_url' )
                                ? esc_url( $canonical )
                                : htmlspecialchars( $canonical, ENT_QUOTES, 'UTF-8' );
                            $new_attrs = preg_replace_callback(
                                '/(\bhref\s*=\s*)(["\'])(.*?)\2/is',
                                static function ( array $am ) use ( $safe_canonical ): string {
                                    return $am[1] . $am[2] . $safe_canonical . $am[2];
                                },
                                $attrs,
                                1
                            );
                            $rewritten[] = [ 'from' => $decoded, 'to' => $canonical ];
                            return '<a' . ( is_string( $new_attrs ) ? $new_attrs : $attrs ) . '>' . $inner . '</a>';
                        }
                        return $m[0];
                    }
                    if ( $unlink_unverified ) {
                        $unlinked[] = $decoded;
                        return $inner;
                    }
                    $unverified[] = $decoded;
                    return $m[0];
                }
                if ( $unlink_unverified ) {
                    $unlinked[] = $decoded;
                    return $inner;
                }
                $unverified[] = $decoded;
                return $m[0];
            },
            $html
        );
        return [
            'body'       => is_string( $repaired ) ? $repaired : $html,
            'rewritten'  => $rewritten,
            'unlinked'   => $unlinked,
            'unverified' => $unverified,
        ];
    }

    /** Tracking query parameters ignored during canonical URL comparison. */
    private const TRACKING_QUERY_PARAMS = [
        'fbclid', 'gclid', 'dclid', 'msclkid', 'mc_cid', 'mc_eid',
        'igshid', '_ga', '_gl', 'yclid', 'oly_enc_id', 'oly_anon_id',
    ];

    public static function norm_url( string $url ): string {
        $trimmed = trim( $url );
        if ( '' === $trimmed ) {
            return '';
        }
        $parts  = parse_url( $trimmed );
        $scheme = is_array( $parts ) && isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
        $host   = is_array( $parts ) && isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
        if ( ! in_array( $scheme, [ 'http', 'https' ], true ) || '' === $host ) {
            return strtolower( rtrim( $trimmed, '/' ) );
        }
        $host = (string) preg_replace( '/^www\./i', '', $host );
        $port = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
        $port_part = '';
        if ( $port > 0 && ! ( 'http' === $scheme && 80 === $port ) && ! ( 'https' === $scheme && 443 === $port ) ) {
            $port_part = ':' . $port;
        }
        $path = isset( $parts['path'] ) ? strtolower( rtrim( (string) $parts['path'], '/' ) ) : '';
        $query_part = '';
        if ( isset( $parts['query'] ) && '' !== (string) $parts['query'] ) {
            $kept = [];
            foreach ( explode( '&', (string) $parts['query'] ) as $pair ) {
                if ( '' === $pair ) {
                    continue;
                }
                $eq = strpos( $pair, '=' );
                if ( false === $eq ) {
                    $k = strtolower( urldecode( $pair ) );
                    $v = '';
                } else {
                    $k = strtolower( urldecode( substr( $pair, 0, $eq ) ) );
                    $v = strtolower( urldecode( substr( $pair, $eq + 1 ) ) );
                }
                if ( '' === $k || 0 === strpos( $k, 'utm_' ) || in_array( $k, self::TRACKING_QUERY_PARAMS, true ) ) {
                    continue;
                }
                $kept[ $k ] = $v;
            }
            if ( ! empty( $kept ) ) {
                ksort( $kept );
                $query_part = '?' . http_build_query( $kept, '', '&', PHP_QUERY_RFC3986 );
            }
        }
        return 'https://' . $host . $port_part . $path . $query_part;
    }

    /** @return string[] */
    private static function extract_links( string $html ): array {
        $out = [];
        if ( preg_match_all( '/<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1/is', $html, $m ) ) {
            $out = array_values( array_filter( array_map( 'trim', $m[2] ), 'strlen' ) );
        }
        return $out;
    }
}
