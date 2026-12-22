<?php
/**
 * PressHub_AI_Research_Story_Scope — fixed, no-AI text helpers for keeping a
 * research article to one story (#455 slice 1, issue #460).
 *
 * Used by the Daily Dossier parser (a story must not join two unrelated
 * events), the topic chooser (the one story, its names and its questions) and
 * the article profile (every section belongs to the story). Matching folds
 * Greek accents and final sigma and accepts common inflections by comparing a
 * word stem (not a bare substring inside another word).
 *
 * @package PressHub_AI_Editor
 * @since 2.134.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Research_Story_Scope {

    /** Folded function words that never make a story term or a named entity. */
    const STOPWORDS = [
        'ο', 'η', 'το', 'οι', 'τα', 'του', 'της', 'των', 'τον', 'την', 'τη', 'στο', 'στη', 'στην', 'στον', 'στους', 'στις', 'στα',
        'και', 'να', 'θα', 'με', 'σε', 'για', 'απο', 'που', 'πως', 'ως', 'αν', 'ή', 'η', 'αλλα', 'από', 'οτι', 'ότι', 'είναι', 'ειναι',
        'δεν', 'μια', 'ένα', 'ενα', 'έναν', 'εναν', 'ένας', 'ενας', 'μία', 'μια', 'αυτό', 'αυτο', 'αυτή', 'αυτη', 'αυτός', 'αυτος',
        'μετα', 'μετά', 'πριν', 'όταν', 'οταν', 'όπως', 'οπως', 'λίγο', 'λιγο', 'μέσα', 'μεσα', 'έξω', 'εξω', 'πάνω', 'πανω', 'κάτω', 'κατω',
        'the', 'of', 'and', 'to', 'in', 'on', 'for', 'at', 'by', 'from', 'with', 'as', 'is', 'are', 'was', 'were', 'be', 'been', 'that',
        'this', 'an', 'its', 'it', 'he', 'she', 'they', 'we', 'you', 'or', 'but', 'not', 'no', 'after', 'before', 'over', 'into', 'about',
        've', 'bir', 'bu', 'şu', 'su', 'ile', 'için', 'icin', 'olan', 'olarak', 'da', 'de', 've', 'en', 'bir', 'çok', 'cok',
    ];

    /** Folded words that look capitalised but are not people or organisations. */
    const NON_ENTITY = [
        'δευτερα', 'τριτη', 'τεταρτη', 'πεμπτη', 'παρασκευη', 'σαββατο', 'κυριακη',
        'ιανουαριος', 'φεβρουαριος', 'μαρτιος', 'απριλιος', 'μαιος', 'ιουνιος', 'ιουλιος', 'αυγουστος', 'σεπτεμβριος', 'οκτωβριος', 'νοεμβριος', 'δεκεμβριος',
        'παραλληλα', 'ξεχωριστα', 'επισης', 'ακομη', 'εντωμεταξυ', 'αντιθετα', 'ωστοσο', 'παραδειγμα', 'συγκεκριμενα',
        'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday',
        'january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december',
    ];

    /** Phrases at the start of a sentence that introduce a separate event. */
    const SEPARATE_EVENT_STARTS = [
        'παραλληλα', 'ξεχωριστα', 'σε αλλη εξελιξη', 'σε αλλη ειδηση', 'σε αλλο μετωπο', 'σε αλλο θεμα',
        'εν τω μεταξυ', 'στο μεταξυ', 'μεταξυ αλλων', 'σε διαφορετικο θεμα', 'σε αλλη υποθεση',
        'meanwhile', 'separately', 'in a separate development', 'in other news', 'on a different matter', 'in a separate case',
    ];

    /** Fold Greek accents, final sigma, case and punctuation into plain words. */
    public static function fold( string $text ): string {
        $text = trim( $text );
        if ( '' === $text ) {
            return '';
        }
        if ( class_exists( 'PressHub_AI_Stakeholders' ) && method_exists( 'PressHub_AI_Stakeholders', 'fold' ) ) {
            return PressHub_AI_Stakeholders::fold( $text );
        }
        $text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
        $text = strtr( $text, [
            'ά' => 'α', 'έ' => 'ε', 'ή' => 'η', 'ί' => 'ι', 'ό' => 'ο', 'ύ' => 'υ', 'ώ' => 'ω',
            'ϊ' => 'ι', 'ΐ' => 'ι', 'ϋ' => 'υ', 'ΰ' => 'υ', 'ς' => 'σ',
            'Ά' => 'α', 'Έ' => 'ε', 'Ή' => 'η', 'Ί' => 'ι', 'Ό' => 'ο', 'Ύ' => 'υ', 'Ώ' => 'ω',
        ] );
        $text = (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text );
        return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
    }

    /** Folded word tokens of a text. @return string[] */
    public static function tokens( string $text ): array {
        $folded = self::fold( $text );
        if ( '' === $folded ) {
            return [];
        }
        return array_values( array_unique( array_filter( explode( ' ', $folded ), 'strlen' ) ) );
    }

    /** Whether one folded token appears in the folded text, allowing Greek case endings. */
    public static function token_in_folded( string $token, string $folded_text ): bool {
        $token = self::fold( $token );
        if ( '' === $token || '' === $folded_text ) {
            return false;
        }
        $len = function_exists( 'mb_strlen' ) ? mb_strlen( $token, 'UTF-8' ) : strlen( $token );
        if ( $len <= 3 ) {
            return 1 === preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $token, '/' ) . '(?![\p{L}\p{N}])/u', $folded_text );
        }
        $prefix_len = min( $len, max( 4, $len - 2 ) );
        $prefix     = function_exists( 'mb_substr' ) ? mb_substr( $token, 0, $prefix_len, 'UTF-8' ) : substr( $token, 0, $prefix_len );
        return 1 === preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $prefix, '/' ) . '/u', $folded_text );
    }

    /** Whether a term (word or short phrase) is mentioned in text. */
    public static function term_in_text( string $term, string $text ): bool {
        $folded = self::fold( $text );
        if ( '' === $folded || '' === trim( $term ) ) {
            return false;
        }
        $folded_term = self::fold( $term );
        if ( '' === $folded_term ) {
            return false;
        }
        if ( function_exists( 'mb_strpos' ) && false !== mb_strpos( $folded, $folded_term ) ) {
            return true;
        }
        foreach ( explode( ' ', $folded_term ) as $word ) {
            if ( in_array( $word, self::STOPWORDS, true ) ) {
                continue;
            }
            if ( self::token_in_folded( $word, $folded ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * First term mentioned in text, or '' when none is.
     *
     * @param string[] $terms Terms to look for.
     */
    public static function matched_term( string $text, array $terms ): string {
        foreach ( $terms as $term ) {
            if ( is_scalar( $term ) && '' !== trim( (string) $term ) && self::term_in_text( (string) $term, $text ) ) {
                return trim( (string) $term );
            }
        }
        return '';
    }

    /** Whether two folded tokens refer to the same word (case endings allowed). */
    public static function tokens_match( string $a, string $b ): bool {
        $a = self::fold( $a );
        $b = self::fold( $b );
        if ( '' === $a || '' === $b ) {
            return false;
        }
        if ( $a === $b ) {
            return true;
        }
        $la = function_exists( 'mb_strlen' ) ? mb_strlen( $a, 'UTF-8' ) : strlen( $a );
        $lb = function_exists( 'mb_strlen' ) ? mb_strlen( $b, 'UTF-8' ) : strlen( $b );
        if ( min( $la, $lb ) < 3 ) {
            return false;
        }
        if ( $la <= 3 || $lb <= 3 ) {
            return $la === $lb; // short acronyms match only exactly.
        }
        $prefix_len = min( $la, $lb, max( 4, min( $la, $lb ) - 2 ) );
        $pa         = function_exists( 'mb_substr' ) ? mb_substr( $a, 0, $prefix_len, 'UTF-8' ) : substr( $a, 0, $prefix_len );
        $pb         = function_exists( 'mb_substr' ) ? mb_substr( $b, 0, $prefix_len, 'UTF-8' ) : substr( $b, 0, $prefix_len );
        return $pa === $pb;
    }

    /**
     * Named people, bodies, places and acronyms in a text (folded tokens).
     * Sentence-first words are skipped unless they are acronyms, so sentence
     * connectors are not reported as names.
     *
     * @return string[] Folded entity tokens.
     */
    public static function named_entities( string $text ): array {
        $out     = [];
        $parts   = preg_split( '/[.!?;·•\n]+/u', $text ) ?: [ $text ];
        foreach ( $parts as $part ) {
            $part = trim( (string) $part );
            if ( '' === $part ) {
                continue;
            }
            if ( ! preg_match_all( '/[\p{L}\p{N}]+/u', $part, $m ) ) {
                continue;
            }
            $tokens = $m[0];
            foreach ( $tokens as $index => $token ) {
                $is_acronym = 1 === preg_match( '/^\p{Lu}{2,}$/u', $token );
                if ( ! $is_acronym && 1 !== preg_match( '/^\p{Lu}/u', $token ) ) {
                    continue;
                }
                if ( 0 === $index && ! $is_acronym ) {
                    continue;
                }
                $folded = self::fold( $token );
                $len    = function_exists( 'mb_strlen' ) ? mb_strlen( $folded, 'UTF-8' ) : strlen( $folded );
                if ( '' === $folded || ( ! $is_acronym && $len < 3 ) || ( $is_acronym && $len < 2 ) ) {
                    continue;
                }
                if ( in_array( $folded, self::STOPWORDS, true ) || in_array( $folded, self::NON_ENTITY, true ) ) {
                    continue;
                }
                $out[ $folded ] = true;
            }
        }
        return array_keys( $out );
    }

    /**
     * First sentence that starts with a separate-event phrase and introduces a
     * named entity that the rest of the story does not mention, or '' when
     * the story covers one event and its consequences.
     */
    public static function separate_event_sentence( array $story ): string {
        $title   = trim( (string) ( $story['title'] ?? '' ) );
        $summary = trim( (string) ( $story['summary'] ?? '' ) );
        $facts   = [];
        foreach ( (array) ( $story['facts'] ?? [] ) as $fact ) {
            if ( is_scalar( $fact ) && '' !== trim( (string) $fact ) ) {
                $facts[] = trim( (string) $fact );
            }
        }
        $text = trim( implode( ' ', array_merge( [ $summary ], $facts ) ) );
        if ( '' === $text ) {
            return '';
        }
        $sentences = preg_split( '/(?<=[.!?;])\s+|\n+/u', $text ) ?: [ $text ];
        foreach ( $sentences as $index => $sentence ) {
            $sentence = trim( (string) $sentence );
            if ( '' === $sentence ) {
                continue;
            }
            $folded = self::fold( $sentence );
            $is_sep = false;
            foreach ( self::SEPARATE_EVENT_STARTS as $start ) {
                if ( preg_match( '/^' . preg_quote( $start, '/' ) . '(?:\s|$)/u', $folded ) ) {
                    $is_sep = true;
                    break;
                }
            }
            if ( ! $is_sep ) {
                continue;
            }
            $in_ents   = self::named_entities( $sentence );
            $rest_text = $title;
            foreach ( $sentences as $j => $other ) {
                if ( (int) $j < (int) $index ) {
                    $rest_text .= ' ' . (string) $other;
                }
            }
            $rest_ents = self::named_entities( $rest_text );
            foreach ( $in_ents as $entity ) {
                $known = false;
                foreach ( $rest_ents as $rest ) {
                    if ( self::tokens_match( $entity, $rest ) ) {
                        $known = true;
                        break;
                    }
                }
                if ( ! $known ) {
                    return $sentence;
                }
            }
        }
        return '';
    }
}
