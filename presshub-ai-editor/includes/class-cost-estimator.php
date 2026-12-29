<?php
/**
 * PressHub_AI_Cost_Estimator — estimated USD cost of a token-log row (2.90.0).
 *
 * Costs are worked out when the log is read, from the tokens, characters and images
 * already stored, so every row logged before this class existed gets a cost too.
 * Nothing is stored and nothing is sent anywhere.
 *
 * Prices are refreshed from the providers' official pages (checked 2026-12-24):
 * the Gemini Developer API paid tier, Standard (not Batch or Flex), from
 * https://aistudio.google.com/docs/pricing, with routed deprecated IDs from
 * https://aistudio.google.com/docs/deprecations; Imagen and Lyria from
 * https://cloud.google.com/model-garden/pricing; DeepSeek from
 * https://api-docs.deepseek.com/quick_start/pricing/; and the Google Cloud
 * Text-to-Speech per-character prices:
 * - Google Search grounding: $14 per 1,000 queries ($0.014 per query); the 5,000 free
 *   queries/month shared across the Gemini key are not deducted (list prices).
 * - DeepSeek Search API and Fetch API: $0.75 per 1,000 successful requests
 *   ($0.00075 each); failed requests are not billed.
 * - DeepSeek text models, peak list prices (accessed 2026-12-24): deepseek-flash
 *   $0.30 input / $1.20 output / $0.006 cache hit per 1M; deepseek-v4-pro $1.32 / $3.96 /
 *   $0.044 per 1M. The legacy deepseek-v4-flash and deepseek-v4-flash-vision-exp names
 *   are accepted and billed at the Flash price. Off-peak half-price hours are not
 *   applied. deepseek-chat and deepseek-reasoner are retired and the current page
 *   publishes no price for them, so they stay unpriced.
 * - Gemini models: see the per-model comments in default_prices(). Gemini 3.8/3.6 Flash,
 *   3.8 Flash TTS, 3.8 Flash-Lite TTS and the robotics preview prices are promo rates
 *   through 2026-12-31; the same pricing page (accessed 2026-12-24) lists their higher
 *   2027 rates, which apply from 2027-01-01 (`PRICES_2027_FROM`, `PRICES_2027`). Each row
 *   is priced by its own `created_at` date, so an old log keeps the promo rate and a
 *   2027 call gets the new one. Retired Gemini IDs with no current published price are
 *   listed in UNPRICED_MODELS and stay unpriced even though their names match a family
 *   fallback (gemini-3.1-flash, gemini-2.0-flash, gemini-2.0-flash-lite, gemini-3-pro,
 *   gemini-1.5-pro-latest, gemini-1.5-flash-latest). They are list prices: free-tier
 *   allowances, credits and taxes are not taken into account, so the provider's billing
 *   page stays the real bill. Change or add prices with the `presshub_ai_cost_prices`
 *   filter (same shape as default_prices(); it receives the effective price-list date as
 *   its second argument).
 *
 * What is counted:
 * - Text calls: prompt tokens at the input price, cached prompt tokens
 *   (metadata.cached_tokens) at the cache price, completion tokens plus thinking tokens
 *   (metadata.thoughts_tokens, which Gemini bills as output but does not include in
 *   candidatesTokenCount) at the output price. Prompts over 200k tokens use the long
 *   prices where the model has them. Social video transcription prompts are mostly audio
 *   and use the audio input price.
 * - Gemini TTS: from the response's token counts (metadata.usage, logged from 2.90.0);
 *   older rows only have characters and are estimated (CHARS_PER_TEXT_TOKEN,
 *   AUDIO_TOKENS_PER_CHAR) and flagged as estimates. Failed TTS requests cost nothing.
 * - Google Cloud TTS: characters at the voice type's price (Chirp 3 HD, Studio, Neural2,
 *   WaveNet, Standard).
 * - Images: a price per successful image for the model (1K for Gemini image models,
 *   the size the plugin asks for; Imagen calls are logged from 2.90.1).
 * - TTS from a provider other than Gemini or Google Cloud is unpriced.
 * - A Gemini model that is not on Google's price page yet (e.g. gemini-3.8-flash) is
 *   priced like the listed model of its family (FAMILY_FALLBACK) and marked ≈ (2.91.1).
 *   A prefix only matches the same variant, so a -lite, -image or -tts model is never
 *   priced as the full model.
 * - Podcast audio rows logged under a Gemini voice name (Kore, Charon...) before 2.72.0
 *   repeat calls already logged under the model, and cost nothing here.
 * - Research web search (2.121.0 / #436): Gemini Search Grounding rows add
 *   $0.014 per query in metadata.queries_run (model tokens are priced separately);
 *   DeepSeek Search/Fetch rows cost $0.00075 per successful request; failed requests
 *   cost nothing. DeepSeek Web Tools (2.131.0 / #452) marks its token rows with
 *   metadata.operation = web_tools, so they are priced as deepseek-flash text
 *   tokens and never as a per-search request (server-side searches are free).
 * - Free: the web scraper, the podcast_audio_run summary row and the "stitched" podcast
 *   audio rows (their characters are already on the per-turn rows).
 *
 * @package PressHub_AI_Editor
 * @since 2.90.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class PressHub_AI_Cost_Estimator {

    /** Date of the price list in default_prices() (all Gemini, DeepSeek, Imagen/Lyria and grounding prices checked 2026-12-24). */
    const PRICES_AS_OF = '2026-12-24';

    /** First row date that uses the higher Gemini rates after the 2026 promotions (#498). */
    const PRICES_2027_FROM = '2027-01-01';

    /**
     * Rates in effect from 2027-01-01 for the Gemini models whose promotional
     * prices end on 2026-12-31 (#498), from the same pricing page (accessed
     * 2026-12-24). Everything else keeps its default_prices() rate.
     */
    const PRICES_2027 = [
        'text' => [
            'gemini-3.8-flash'                         => [ 'in' => 1.50, 'out' => 7.50, 'cache' => 0.15 ],
            'gemini-3.7-flash'                         => [ 'in' => 1.50, 'out' => 7.50, 'cache' => 0.15 ],
            'gemini-3.6-flash'                         => [ 'in' => 1.50, 'out' => 7.50, 'cache' => 0.15 ],
            'gemini-3.5-flash'                         => [ 'in' => 1.50, 'out' => 7.50, 'cache' => 0.15 ],
            'gemini-2.5-pro'                           => [ 'in' => 1.50, 'out' => 7.50, 'cache' => 0.15 ],
            'gemini-robotics-er-2-preview'             => [ 'in' => 2.00, 'out' => 10.00 ],
            'gemini-robotics-er-2-streaming-preview'   => [ 'in' => 2.00, 'out' => 10.00 ],
        ],
        'tts'  => [
            'gemini-3.8-flash-tts'      => [ 'in' => 1.00, 'out' => 18.00 ],
            'gemini-3.8-flash-lite-tts' => [ 'in' => 1.00, 'out' => 12.00 ],
        ],
    ];

    /** Prompt size above which models with long-context prices cost more. */
    const LONG_CONTEXT_TOKENS = 200000;

    /** Price of a Gemini serving tier against Standard (2.92.0). Flex and Batch (2.107.0) are half price; Batch also covers images and speech. */
    const TIER_FACTORS = [ 'flex' => 0.5, 'batch' => 0.5 ];

    /** Greek text in Gemini's tokenizer, about three characters per token. */
    const CHARS_PER_TEXT_TOKEN = 3.0;

    /**
     * Audio tokens per character of script: Gemini TTS audio is 25 tokens per second and
     * a Greek newsreader speaks about 17.5 characters per second.
     */
    const AUDIO_TOKENS_PER_CHAR = 1.43;

    /**
     * Listed models that price a Gemini model Google's page does not list yet (2.91.1),
     * by family. The cost is then marked as an estimate (≈).
     */
    const FAMILY_FALLBACK = [
        'image'     => 'gemini-3.1-flash-image',
        'tts'       => 'gemini-3.1-flash-tts',
        'pro'       => 'gemini-3.1-pro',
        'flash-lite' => 'gemini-3.5-flash-lite',
        'flash'     => 'gemini-3.8-flash',
    ];

    /**
     * Known Gemini IDs with no current published price (retired or never listed).
     * They are reported to the operator and stay unpriced: FAMILY_FALLBACK never prices them.
     */
    const UNPRICED_MODELS = [
        'gemini-3.1-flash',
        'gemini-2.0-flash',
        'gemini-2.0-flash-lite',
        'gemini-3-pro',
        'gemini-1.5-pro-latest',
        'gemini-1.5-flash-latest',
    ];

    /** Gemini TTS model assumed for a TTS row whose model field holds a voice name. */
    const DEFAULT_TTS_MODEL = 'gemini-3.1-flash-tts';

    /** Google Cloud TTS price for a voice whose type is not recognised (Neural2/WaveNet). */
    const DEFAULT_CLOUD_TTS_PER_M_CHARS = 16.0;

    /** @var array<string,array> Cached price tables by effective price-list date. */
    private static $prices = [];

    /**
     * The price table, in USD.
     *
     * - text:  model prefix => [ in, out, cache, in_long?, out_long?, cache_long?, audio_in? ] per 1M tokens.
     * - tts:   model prefix => [ in (text), out (audio) ] per 1M tokens.
     * - image: model prefix => price per image.
     * - music: model prefix => price per song/request.
     * - cloud_tts: voice type (matched in the voice name, in this order) => per 1M characters.
     *
     * The longest matching prefix wins, so `gemini-2.5-flash-lite` beats `gemini-2.5-flash`.
     */
    public static function default_prices( ?string $date = null ): array {
        $prices = [
            'text'  => [
                // DeepSeek text models (#436, #496), peak list prices per 1M tokens from
                // https://api-docs.deepseek.com/quick_start/pricing/ (accessed 2026-12-24).
                // Off-peak half-price hours are not applied. deepseek-v4-flash and
                // deepseek-v4-flash-vision-exp are legacy names still accepted and billed
                // at the Flash price. deepseek-chat and deepseek-reasoner are retired and
                // the current page publishes no price for them, so they stay unpriced.
                'deepseek-flash'                                => [ 'in' => 0.30, 'out' => 1.20, 'cache' => 0.006 ],
                'deepseek-v4-flash'                             => [ 'in' => 0.30, 'out' => 1.20, 'cache' => 0.006 ],
                'deepseek-v4-flash-vision-exp'                  => [ 'in' => 0.30, 'out' => 1.20, 'cache' => 0.006 ],
                'deepseek-v4-pro'                               => [ 'in' => 1.32, 'out' => 3.96, 'cache' => 0.044 ],

                // Gemini Developer API paid tier, Standard (not Batch or Flex), from
                // https://aistudio.google.com/docs/pricing (accessed 2026-12-24).
                // Routed deprecated IDs use the replacement model's rates from
                // https://aistudio.google.com/docs/deprecations (accessed 2026-12-24).
                // Gemini 4 Helium: Google lists the model code as gemini-helium; the
                // operator's configured alias is gemini-4-helium.
                'gemini-4-carbon'                               => [ 'in' => 4.00, 'out' => 20.00, 'cache' => 0.20 ],
                'gemini-4-neon'                                 => [ 'in' => 3.00, 'out' => 15.00, 'cache' => 0.15 ],
                'gemini-helium'                                 => [ 'in' => 1.50, 'out' => 7.50, 'cache' => 0.075 ],
                'gemini-4-helium'                               => [ 'in' => 1.50, 'out' => 7.50, 'cache' => 0.075 ],
                'gemini-4-hydrogen'                             => [ 'in' => 1.50, 'out' => 7.50, 'cache' => 0.075 ],
                // gemini-4-argon is deprecated and routes to gemini-4-carbon at Carbon rates.
                'gemini-4-argon'                                => [ 'in' => 4.00, 'out' => 20.00, 'cache' => 0.20 ],
                // 3.8 Flash and 3.6 Flash: $0.75 / $3.75 / $0.075 through 2026-12-31;
                // $1.50 / $7.50 / $0.15 from 2027-01-01 (PRICES_2027).
                'gemini-3.8-flash'                              => [ 'in' => 0.75, 'out' => 3.75, 'cache' => 0.075 ],
                // gemini-3.7-flash routes to gemini-3.8-flash.
                'gemini-3.7-flash'                              => [ 'in' => 0.75, 'out' => 3.75, 'cache' => 0.075 ],
                'gemini-3.6-flash'                              => [ 'in' => 0.75, 'out' => 3.75, 'cache' => 0.075 ],
                // gemini-3.5-flash routes to gemini-3.6-flash.
                'gemini-3.5-flash'                              => [ 'in' => 0.75, 'out' => 3.75, 'cache' => 0.075 ],
                'gemini-3.5-flash-lite'                         => [ 'in' => 0.30, 'out' => 2.50, 'cache' => 0.03 ],
                'gemini-3.1-flash-lite'                         => [ 'in' => 0.25, 'out' => 1.50, 'cache' => 0.025, 'audio_in' => 0.50 ],
                'gemini-3.1-pro'                                => [ 'in' => 2.00, 'out' => 12.00, 'cache' => 0.20, 'in_long' => 4.00, 'out_long' => 18.00, 'cache_long' => 0.40 ],
                'gemini-3-flash'                                => [ 'in' => 0.50, 'out' => 3.00, 'cache' => 0.05, 'audio_in' => 1.00 ],
                'gemini-2.5-flash-lite'                         => [ 'in' => 0.10, 'out' => 0.40, 'cache' => 0.01, 'audio_in' => 0.30 ],
                // gemini-2.5-pro routes to gemini-3.8-flash at 3.8 Flash rates.
                'gemini-2.5-pro'                                => [ 'in' => 0.75, 'out' => 3.75, 'cache' => 0.075 ],
                // gemini-2.5-flash routes to gemini-3.5-flash-lite at its rates.
                'gemini-2.5-flash'                              => [ 'in' => 0.30, 'out' => 2.50, 'cache' => 0.03 ],
                // Discovered Gemini models whose text-token rates are published; PressHub
                // tasks do not log them yet, and audio/video modalities can cost more.
                'gemini-live-1'                                 => [ 'in' => 0.75, 'out' => 4.50, 'cache' => 0.0375 ],
                'gemini-live-duplex-1'                          => [ 'in' => 1.50, 'out' => 7.50, 'cache' => 0.075 ],
                'gemini-4-live'                                 => [ 'in' => 0.75, 'out' => 4.50 ],
                'gemini-4-live-translate'                       => [ 'in' => 3.50, 'out' => 21.00 ],
                'gemini-3.8-live'                               => [ 'in' => 0.75, 'out' => 4.50 ],
                'gemini-3.1-flash-live-preview'                 => [ 'in' => 0.75, 'out' => 4.50 ],
                'gemini-3.5-live-translate-preview'             => [ 'in' => 3.50, 'out' => 21.00 ],
                'gemini-transcribe-1'                           => [ 'in' => 1.25, 'out' => 7.50 ],
                'gemini-transcribe-live-1'                      => [ 'in' => 2.50, 'out' => 15.00 ],
                'gemini-3.5-transcribe'                         => [ 'in' => 2.00, 'out' => 12.00 ],
                'gemini-3.5-transcribe-live'                    => [ 'in' => 3.50, 'out' => 21.00 ],
                'gemini-2.5-flash-native-audio-preview-12-2025' => [ 'in' => 0.50, 'out' => 2.00 ],
                'gemini-omni-1.2-flash'                         => [ 'in' => 1.50, 'out' => 9.00 ],
                'genie-4'                                       => [ 'in' => 1.50, 'out' => 9.00 ],
                'gemini-decision-2'                             => [ 'in' => 0.10, 'out' => 0.00 ],
                'gemini-decision-1'                             => [ 'in' => 0.10, 'out' => 0.00 ],
                'gemini-embedding-2'                            => [ 'in' => 0.20, 'out' => 0.00 ],
                'gemini-embedding-001'                          => [ 'in' => 0.15, 'out' => 0.00 ],
                // Robotics ER 2 preview: $1.00 / $5.00 through 2026-12-31; $2.00 / $10.00 from 2027-01-01 (PRICES_2027).
                'gemini-robotics-er-2-preview'                  => [ 'in' => 1.00, 'out' => 5.00 ],
                'gemini-robotics-er-2-streaming-preview'        => [ 'in' => 1.00, 'out' => 5.00 ],
            ],
            'tts'   => [
                // https://aistudio.google.com/docs/pricing (accessed 2026-12-24).
                // 3.8 Flash TTS and Flash-Lite TTS: $0.50 / $9.00 and $0.50 / $6.00
                // through 2026-12-31; $1.00 / $18.00 and $1.00 / $12.00 from 2027-01-01 (PRICES_2027).
                'gemini-3.8-flash-tts'        => [ 'in' => 0.50, 'out' => 9.00 ],
                'gemini-3.8-flash-lite-tts'   => [ 'in' => 0.50, 'out' => 6.00 ],
                'gemini-3.1-flash-tts'        => [ 'in' => 1.00, 'out' => 20.00 ],
                'gemini-2.5-flash-preview-tts' => [ 'in' => 0.50, 'out' => 10.00 ],
                'gemini-2.5-pro-preview-tts'  => [ 'in' => 1.00, 'out' => 20.00 ],
            ],
            // Per single successful billable request/query, USD (#436):
            // DeepSeek Search/Fetch $0.75 per 1,000 successful requests
            // (https://api-docs.deepseek.com/quick_start/pricing/, accessed 2026-12-24);
            // Google Search grounding $14 per 1,000 queries
            // (https://aistudio.google.com/docs/pricing, accessed 2026-12-24).
            'request' => [
                'gemini_search_grounding' => 0.014,
                'deepseek_search'         => 0.00075,
                'deepseek_fetch'          => 0.00075,
            ],
            // Per successful song/request, USD (Google AI Studio pricing, accessed 2026-12-24).
            'music' => [
                'lyria-4'              => 0.10,
                'lyria-3.5'            => 0.08,
                'lyria-3-clip-preview' => 0.04,
                'lyria-3-pro-preview'  => 0.08,
            ],
            'image' => [
                // Google AI Studio pricing (accessed 2026-12-24): price of one 1K image.
                'gemini-nano-banana-3'        => 0.0336,
                'gemini-nano-banana-2.1'      => 0.0336,
                'gemini-3.1-flash-image'      => 0.067,
                'gemini-3.1-flash-lite-image' => 0.0336,
                'gemini-3-pro-image'          => 0.134,
                'gemini-2.5-flash-image'      => 0.039,
                // Imagen prices from https://cloud.google.com/model-garden/pricing (accessed 2026-12-24).
                'imagen-4.0-fast'        => 0.02,
                'imagen-4.0-ultra'       => 0.06,
                'imagen-4.0'             => 0.04,
                'imagen-3.0'             => 0.04,
            ],
            'cloud_tts' => [
                'chirp3-hd' => 30.0,
                'chirp-hd'  => 30.0,
                'studio'    => 160.0,
                'neural2'   => 16.0,
                'wavenet'   => 16.0,
                'polyglot'  => 16.0,
                'news'      => 16.0,
                'standard'  => 4.0,
            ],
        ];
        if ( self::PRICES_2027_FROM === self::rate_period( $date ) ) {
            foreach ( self::PRICES_2027 as $kind => $rates ) {
                foreach ( $rates as $model => $rate ) {
                    $prices[ $kind ][ $model ] = $rate;
                }
            }
        }
        return $prices;
    }

    /** Effective price-list date for a calendar date or row date: PRICES_AS_OF or PRICES_2027_FROM. */
    private static function rate_period( ?string $date = null ): string {
        $date = trim( (string) ( null === $date ? self::today_date() : $date ) );
        if ( preg_match( '/^(\d{4}-\d{2}-\d{2})/', $date, $m ) ) {
            $date = $m[1];
        }
        if ( '' === $date ) {
            $date = self::today_date();
        }
        return $date >= self::PRICES_2027_FROM ? self::PRICES_2027_FROM : self::PRICES_AS_OF;
    }

    /** Site-local date of a token-log row (created_at), or today when the row has no date. */
    private static function row_date( array $row ): string {
        $raw = $row['created_at'] ?? '';
        if ( is_numeric( $raw ) && (int) $raw > 0 ) {
            return gmdate( 'Y-m-d', (int) $raw );
        }
        $raw = trim( (string) $raw );
        if ( preg_match( '/^(\d{4}-\d{2}-\d{2})/', $raw, $m ) ) {
            return $m[1];
        }
        return self::today_date();
    }

    private static function today_date(): string {
        if ( function_exists( 'current_time' ) ) {
            $now = current_time( 'mysql' );
            if ( is_string( $now ) && preg_match( '/^(\d{4}-\d{2}-\d{2})/', $now, $m ) ) {
                return $m[1];
            }
        }
        return gmdate( 'Y-m-d' );
    }

    /**
     * The price table after the `presshub_ai_cost_prices` filter, for the
     * row date (or today when omitted). The filter receives the effective
     * price-list date (PRICES_AS_OF or PRICES_2027_FROM) as its second argument.
     */
    public static function prices( ?string $date = null ): array {
        $period = self::rate_period( $date );
        if ( ! isset( self::$prices[ $period ] ) ) {
            $prices = self::default_prices( $period );
            if ( function_exists( 'apply_filters' ) ) {
                $filtered = apply_filters( 'presshub_ai_cost_prices', $prices, $period );
                if ( is_array( $filtered ) ) {
                    $prices = $filtered;
                }
            }
            self::$prices[ $period ] = $prices;
        }
        return self::$prices[ $period ];
    }

    /** Forget the cached price tables (tests). */
    public static function reset(): void {
        self::$prices = [];
    }

    /**
     * Estimated cost of one token-log row.
     *
     * @param array $row Row of the token-log table (metadata as JSON text or array).
     * @return array{usd: float, priced: bool, estimated: bool, basis: string, thoughts_tokens: int, tier: string, saved_usd: float}
     *               basis: text | tts | cloud_tts | image | music | request | free | none (nothing billed) | unpriced.
     *               thoughts_tokens: Gemini thinking tokens billed on a text row (0 otherwise).
     *               tier: the Gemini serving tier with its own price ('flex'), '' for Standard.
     *               saved_usd: what the tier saved against the Standard price.
     */
    public static function estimate( array $row ): array {
        $action    = (string) ( $row['action_trigger'] ?? '' );
        $provider  = strtolower( (string) ( $row['provider'] ?? '' ) );
        $model     = self::normalize_model( (string) ( $row['model'] ?? '' ) );
        $prompt    = max( 0, (int) ( $row['prompt_tokens'] ?? 0 ) );
        $output    = max( 0, (int) ( $row['completion_tokens'] ?? 0 ) );
        $units     = max( 0, (int) ( $row['metric_units'] ?? 0 ) );
        $is_ok     = 'error' !== strtolower( (string) ( $row['status'] ?? 'success' ) );
        $note      = (string) ( $row['error_message'] ?? '' );
        $meta      = self::metadata( $row['metadata'] ?? null );
        $rate_date = self::row_date( $row );

        // Free work and summary rows whose cost is already on other rows.
        if ( 'scraper' === $provider || 'run' === $model || '_run' === substr( $action, -4 )
            || 'topic_stitched' === $model || 'whole_script_stitched' === $note || preg_match( '/^\d+_topics$/', $note ) ) {
            return self::result( 0.0, true, false, 'free' );
        }

        // Research web search (#436): per successful request/query billing, with
        // Gemini grounding model tokens priced separately.
        if ( self::is_web_search_row( $action, $provider, $meta ) ) {
            return self::web_search( $provider, $model, $prompt, $output, $is_ok, $meta, $rate_date );
        }

        // Music: one price per successful song/request (Lyria).
        if ( 0 === strpos( $model, 'lyria-' ) ) {
            if ( ! $is_ok ) {
                return self::result( 0.0, true, false, 'none' );
            }
            $price = self::match( self::prices( $rate_date )['music'] ?? [], $model );
            if ( null === $price ) {
                return self::result( 0.0, false, false, 'unpriced' );
            }
            return self::result( (float) $price, true, false, 'music' );
        }

        // Images: one price per image that came back. Featured, Shorts and social
        // post generations share the image price table (#575 action split).
        if ( in_array( $action, [ 'generate_featured_image', 'generate_short_image', 'generate_social_image' ], true ) || self::is_image_model( $model ) ) {
            if ( ! $is_ok ) {
                return self::result( 0.0, true, false, 'none' );
            }
            $price = self::match( self::prices( $rate_date )['image'] ?? [], $model );
            $guess = false;
            if ( null === $price && null !== ( $family = self::family_model( $model ) ) ) {
                $price = self::match( self::prices( $rate_date )['image'] ?? [], $family );
                $guess = null !== $price;
            }
            if ( null === $price ) {
                return self::result( 0.0, false, false, 'unpriced' );
            }
            return self::tiered( self::result( (float) $price, true, $guess, 'image' ), $provider, $meta );
        }

        // Text-to-speech: rows with characters and no tokens, or a TTS model.
        $is_tts = false !== strpos( $model, 'tts' )
            || ( 0 === $prompt && 0 === $output && $units > 0
                && ( false !== stripos( $action, 'audio' ) || false !== stripos( $action, 'tts' ) || false !== stripos( $action, 'narrat' )
                    || in_array( $provider, [ 'gemini', 'google_cloud', 'google_cloud_tts', 'gemini_tts' ], true ) ) );
        if ( $is_tts ) {
            if ( ! $is_ok ) {
                return self::result( 0.0, true, false, 'none' );
            }
            // Before 2.72.0 the podcast synthesizer logged every Gemini turn a second time,
            // under the voice name (Kore, Charon...), next to the API client's row under the
            // model. Those rows repeat calls already counted.
            if ( 'podcast_audio' === $action && in_array( $provider, [ 'gemini', 'gemini_tts' ], true ) && 0 !== strpos( $model, 'gemini' ) ) {
                return self::result( 0.0, true, false, 'duplicate' );
            }
            if ( in_array( $provider, [ 'google_cloud', 'google_cloud_tts' ], true ) ) {
                return self::cloud_tts( $model, $units, $rate_date );
            }
            if ( in_array( $provider, [ '', 'gemini', 'gemini_tts' ], true ) ) {
                return self::tiered( self::gemini_tts( $model, $units, $meta, $rate_date ), $provider, $meta );
            }
            // TTS from another provider (e.g. OpenAI tts-1): no price known.
            return self::result( 0.0, false, false, 'unpriced' );
        }

        if ( 0 === $prompt && 0 === $output ) {
            return self::result( 0.0, true, false, 'none' );
        }

        $price = self::match( self::prices( $rate_date )['text'] ?? [], $model );
        $guess = false;
        if ( null === $price && null !== ( $family = self::family_model( $model ) ) ) {
            $price = self::match( self::prices( $rate_date )['text'] ?? [], $family );
            $guess = null !== $price;
        }
        if ( null === $price ) {
            return self::result( 0.0, false, false, 'unpriced' );
        }
        $cached   = min( $prompt, max( 0, (int) ( $meta['cached_tokens'] ?? 0 ) ) );
        $thoughts = max( 0, (int) ( $meta['thoughts_tokens'] ?? 0 ) );
        $long     = $prompt > self::LONG_CONTEXT_TOKENS;
        $in_rate  = (float) ( $long && isset( $price['in_long'] ) ? $price['in_long'] : ( $price['in'] ?? 0 ) );
        if ( 'social_video_transcribe' === $action && isset( $price['audio_in'] ) ) {
            $in_rate = (float) $price['audio_in'];
        }
        $out_rate   = (float) ( $long && isset( $price['out_long'] ) ? $price['out_long'] : ( $price['out'] ?? 0 ) );
        $cache_rate = (float) ( $long && isset( $price['cache_long'] ) ? $price['cache_long'] : ( $price['cache'] ?? $in_rate ) );

        $usd = ( ( $prompt - $cached ) * $in_rate + $cached * $cache_rate + ( $output + $thoughts ) * $out_rate ) / 1000000;

        // Gemini Flex (2.92.0): every token at half the Standard price.
        $tier = 'gemini' === $provider ? strtolower( (string) ( $meta['service_tier'] ?? '' ) ) : '';
        if ( isset( self::TIER_FACTORS[ $tier ] ) ) {
            $tiered = $usd * self::TIER_FACTORS[ $tier ];
            return self::result( $tiered, true, $guess, 'text', $thoughts, $tier, $usd - $tiered );
        }
        return self::result( $usd, true, $guess, 'text', $thoughts );
    }

    /**
     * Whether a token-log row is a research web search call that bills per request.
     */
    private static function is_web_search_row( string $action, string $provider, array $meta ): bool {
        if ( 'research_web_search' !== $action ) {
            return false;
        }
        if ( 'deepseek' === $provider ) {
            $operation = strtolower( (string) ( $meta['operation'] ?? 'search' ) );
            return in_array( $operation, [ 'search', 'fetch' ], true );
        }
        if ( 'gemini' === $provider ) {
            $operation = strtolower( (string) ( $meta['operation'] ?? 'grounding' ) );
            return in_array( $operation, [ 'grounding', '' ], true );
        }
        return false;
    }

    /**
     * Per-request research web search cost (#436).
     *
     * DeepSeek Search and Fetch bill $0.75 per 1,000 successful requests; a failed
     * request costs nothing. Gemini Search Grounding bills $14 per 1,000 queries
     * (metadata.queries_run, else metadata.queries, else one query) plus the
     * model's own token price when the grounded response logged tokens. The shared
     * 5,000 free grounding queries a month are not deducted here.
     */
    private static function web_search( string $provider, string $model, int $prompt, int $output, bool $is_ok, array $meta, ?string $date = null ): array {
        if ( ! $is_ok ) {
            return self::result( 0.0, true, false, 'none' );
        }
        if ( 'deepseek' === $provider ) {
            $operation = strtolower( (string) ( $meta['operation'] ?? 'search' ) );
            if ( 'fetch' !== $operation ) {
                $operation = 'search';
            }
            $price = self::prices( $date )['request'][ 'deepseek_' . $operation ] ?? null;
            if ( null === $price ) {
                return self::result( 0.0, false, false, 'unpriced' );
            }
            return self::result( (float) $price, true, false, 'request' );
        }

        $rate = self::prices( $date )['request']['gemini_search_grounding'] ?? null;
        if ( null === $rate ) {
            return self::result( 0.0, false, false, 'unpriced' );
        }
        $queries = 1;
        if ( isset( $meta['queries_run'] ) && is_array( $meta['queries_run'] ) ) {
            $queries = count( $meta['queries_run'] );
        } elseif ( isset( $meta['queries'] ) && is_array( $meta['queries'] ) ) {
            $queries = count( $meta['queries'] );
        }
        $usd      = max( 0, $queries ) * (float) $rate;
        $thoughts = 0;
        $guess    = false;
        if ( $prompt > 0 || $output > 0 ) {
            $price = self::match( self::prices( $date )['text'] ?? [], $model );
            if ( null === $price && null !== ( $family = self::family_model( $model ) ) ) {
                $price = self::match( self::prices( $date )['text'] ?? [], $family );
                $guess = null !== $price;
            }
            if ( null === $price ) {
                return self::result( 0.0, false, false, 'unpriced' );
            }
            $cached   = min( $prompt, max( 0, (int) ( $meta['cached_tokens'] ?? 0 ) ) );
            $thoughts = max( 0, (int) ( $meta['thoughts_tokens'] ?? 0 ) );
            $long     = $prompt > self::LONG_CONTEXT_TOKENS;
            $in_rate  = (float) ( $long && isset( $price['in_long'] ) ? $price['in_long'] : ( $price['in'] ?? 0 ) );
            $out_rate = (float) ( $long && isset( $price['out_long'] ) ? $price['out_long'] : ( $price['out'] ?? 0 ) );
            $cache_rate = (float) ( $long && isset( $price['cache_long'] ) ? $price['cache_long'] : ( $price['cache'] ?? $in_rate ) );
            $usd += ( ( $prompt - $cached ) * $in_rate + $cached * $cache_rate + ( $output + $thoughts ) * $out_rate ) / 1000000;
        }
        return self::result( $usd, true, $guess, 'request', $thoughts );
    }

    /**
     * An image or speech estimate at its Gemini tier's price (2.107.0: Batch). Flex
     * serves text only, so only a tier in TIER_FACTORS logged on a Gemini row counts.
     */
    private static function tiered( array $result, string $provider, array $meta ): array {
        $tier = 'gemini' === $provider ? strtolower( (string) ( $meta['service_tier'] ?? '' ) ) : '';
        if ( ! isset( self::TIER_FACTORS[ $tier ] ) || empty( $result['priced'] ) ) {
            return $result;
        }
        $full = (float) $result['usd'];
        $paid = $full * self::TIER_FACTORS[ $tier ];
        return self::result( $paid, true, (bool) $result['estimated'], (string) $result['basis'], 0, $tier, $full - $paid );
    }

    /**
     * Gemini TTS: the response's token counts when logged, else an estimate from characters.
     */
    private static function gemini_tts( string $model, int $chars, array $meta, ?string $date = null ): array {
        $table = self::prices( $date )['tts'] ?? [];
        $price = self::match( $table, $model );
        $guess = false;
        if ( null === $price ) {
            // A TTS model Google does not list yet, or a voice name in the model field: assume the default model.
            $price = self::match( $table, self::DEFAULT_TTS_MODEL );
            $guess = true;
        }
        if ( null === $price ) {
            return self::result( 0.0, false, false, 'unpriced' );
        }
        $usage = is_array( $meta['usage'] ?? null ) ? $meta['usage'] : [];
        if ( isset( $usage['prompt_tokens'] ) || isset( $usage['output_tokens'] ) ) {
            $in  = max( 0, (int) ( $usage['prompt_tokens'] ?? 0 ) );
            $out = max( 0, (int) ( $usage['output_tokens'] ?? 0 ) );
        } else {
            $in    = (int) round( $chars / self::CHARS_PER_TEXT_TOKEN );
            $out   = (int) round( $chars * self::AUDIO_TOKENS_PER_CHAR );
            $guess = true;
        }
        $usd = ( $in * (float) ( $price['in'] ?? 0 ) + $out * (float) ( $price['out'] ?? 0 ) ) / 1000000;
        return self::result( $usd, true, $guess, 'tts' );
    }

    /**
     * Google Cloud TTS: characters at the voice type's price.
     */
    private static function cloud_tts( string $voice, int $chars, ?string $date = null ): array {
        $rate  = null;
        foreach ( (array) ( self::prices( $date )['cloud_tts'] ?? [] ) as $type => $per_m ) {
            if ( '' !== (string) $type && false !== stripos( $voice, (string) $type ) ) {
                $rate = (float) $per_m;
                break;
            }
        }
        $guess = null === $rate;
        $rate  = $rate ?? self::DEFAULT_CLOUD_TTS_PER_M_CHARS;
        return self::result( $chars * $rate / 1000000, true, $guess, 'cloud_tts' );
    }

    /**
     * Value of the longest key of $table that $model starts with, or null.
     */
    private static function match( array $table, string $model ) {
        $best  = null;
        $len   = 0;
        $flags = self::variant_flags( $model );
        foreach ( $table as $prefix => $value ) {
            $prefix = strtolower( (string) $prefix );
            // A prefix of another variant does not match: gemini-3.5-flash is not gemini-3.5-flash-lite.
            if ( '' !== $prefix && 0 === strpos( $model, $prefix ) && strlen( $prefix ) > $len && self::variant_flags( $prefix ) === $flags ) {
                $best = $value;
                $len  = strlen( $prefix );
            }
        }
        return $best;
    }

    /**
     * The variant words of a model id that change its price.
     */
    private static function variant_flags( string $model ): array {
        return [
            'lite'  => false !== strpos( $model, '-lite' ),
            'image' => false !== strpos( $model, '-image' ),
            'tts'   => false !== strpos( $model, '-tts' ),
        ];
    }

    /**
     * The listed model that prices an unlisted Gemini model of the same family, or null.
     * Known no-price models stay null so they are never guessed through a family rate.
     */
    public static function family_model( string $model ): ?string {
        $model = self::normalize_model( $model );
        if ( 0 !== strpos( $model, 'gemini' ) || in_array( $model, self::UNPRICED_MODELS, true ) ) {
            return null;
        }
        $f = self::FAMILY_FALLBACK;
        if ( false !== strpos( $model, '-image' ) ) {
            return $f['image'];
        }
        if ( false !== strpos( $model, '-tts' ) ) {
            return $f['tts'];
        }
        if ( false !== strpos( $model, '-pro' ) ) {
            return $f['pro'];
        }
        if ( false !== strpos( $model, 'flash-lite' ) ) {
            return $f['flash-lite'];
        }
        if ( false !== strpos( $model, 'flash' ) ) {
            return $f['flash'];
        }
        return null;
    }

    private static function is_image_model( string $model ): bool {
        return 0 === strpos( $model, 'imagen' ) || ( false !== strpos( $model, '-image' ) && 0 === strpos( $model, 'gemini' ) );
    }

    private static function normalize_model( string $model ): string {
        return strtolower( trim( (string) preg_replace( '#^models/#', '', trim( $model ) ) ) );
    }

    /**
     * @param mixed $raw JSON text or array.
     */
    private static function metadata( $raw ): array {
        if ( is_array( $raw ) ) {
            return $raw;
        }
        if ( is_string( $raw ) && '' !== $raw ) {
            $decoded = json_decode( $raw, true );
            return is_array( $decoded ) ? $decoded : [];
        }
        return [];
    }

    private static function result( float $usd, bool $priced, bool $estimated, string $basis, int $thoughts = 0, string $tier = '', float $saved = 0.0 ): array {
        return [
            'usd'             => round( max( 0.0, $usd ), 6 ),
            'priced'          => $priced,
            'estimated'       => $estimated,
            'basis'           => $basis,
            'thoughts_tokens' => $thoughts,
            'tier'            => $tier,
            'saved_usd'       => round( max( 0.0, $saved ), 6 ),
        ];
    }
}
