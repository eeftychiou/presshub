# PressHub settings inventory

> Generated from `presshub-ai-editor/includes/settings-registry-data.php` by
> `php presshub-ai-editor/scripts/settings-inventory.php`. Do not edit by hand:
> change the registry and run the script. CI fails when this file is stale.

Every option belongs to one section of PressHub → Settings (`admin.php?page=presshub-ai&section=<slug>`), and that section's Save writes it. The Stored as column gives the option's former page and tab (`ai` options were on the AI settings page, `social` options on Social settings).

## Summary

| Section | Options | Not shown on screen | Secrets |
|---|---|---|---|
| Connections (`connections`) | 39 | 4 | 11 |
| AI models (`ai-models`) | 79 | 0 | 0 |
| Writing & QA (`writing-qa`) | 32 | 0 | 0 |
| Daily Briefing (`daily-briefing`) | 148 | 0 | 0 |
| Editorial knowledge (`editorial-knowledge`) | 18 | 0 | 0 |
| Social publishing (`social-publishing`) | 107 | 0 | 0 |
| Social listening (`social-listening`) | 32 | 0 | 0 |
| Site & system (`site-system`) | 20 | 0 | 0 |
| **Total** | **475** | | |

**Scheduled for removal:** 0 option(s). **Removed by the clean-up (#237):** 56 option(s); both lists are at the end.

## Connections (`connections`, 39)

| Option | Label | Type | Unit | Stored as | Notes |
|---|---|---|---|---|---|
| `presshub_ai_remove_github_token` | Remove github token | boolean |  | ai / advanced | not shown on screen, removes `presshub_ai_github_token` |
| `presshub_ai_github_token` | GitHub Token (optional) | string |  | ai / advanced | secret, masked |
| `presshub_ai_press_inbox_host` | Mail server (IMAP host) | string |  | ai / briefing | needs `presshub_ai_press_inbox_enabled` on, was: Incoming Mail Server (IMAP) |
| `presshub_ai_press_inbox_port` | Mail server port | integer | port | ai / briefing | needs `presshub_ai_press_inbox_enabled` on, was: Port |
| `presshub_ai_press_inbox_encryption` | Mail server encryption | string |  | ai / briefing | needs `presshub_ai_press_inbox_enabled` on, was: Incoming Mail Server (IMAP) |
| `presshub_ai_press_inbox_verify_ssl` | Verify the mail server certificate | string |  | ai / briefing | checkbox, needs `presshub_ai_press_inbox_enabled` on, was: Incoming Mail Server (IMAP) |
| `presshub_ai_press_inbox_username` | Mailbox Username | string |  | ai / briefing | needs `presshub_ai_press_inbox_enabled` on |
| `presshub_ai_press_inbox_password` | Mailbox Password | string |  | ai / briefing | secret, masked, needs `presshub_ai_press_inbox_enabled` on |
| `presshub_ai_remove_press_inbox_password` | Remove press inbox password | string |  | ai / briefing | not shown on screen, removes `presshub_ai_press_inbox_password` |
| `presshub_ai_press_inbox_timeout` | Mail server timeout (s) | integer | s | ai / briefing | needs `presshub_ai_press_inbox_enabled` on, was: Inbox Limits |
| `presshub_social_worker_mode` | Worker Connection Mode | string |  | social / worker |  |
| `presshub_social_worker_url` | Worker Service Endpoint | string |  | social / worker |  |
| `presshub_social_worker_secret` | Worker Secret Token | string |  | social / worker | secret, masked |
| `presshub_social_export_pull_token` | Export Pull Token | string |  | social / worker | secret, masked |
| `presshub_social_worker_timeout` | Worker timeout (s) | integer | s | social / worker | was: Worker Timeout |
| `presshub_social_meta_page_id` | Facebook Page ID | string |  | social / credentials |  |
| `presshub_social_meta_access_token` | Meta Page Access Token | string |  | social / credentials | secret, masked |
| `presshub_social_instagram_account_id` | Instagram Account ID | string |  | social / credentials |  |
| `presshub_social_twitter_bearer_token` | X bearer token | string |  | social / credentials | secret, masked, was: Twitter Bearer Token |
| `presshub_social_twitter_access_token` | X access token | string |  | social / credentials | secret, masked, was: Twitter Access Token |
| `presshub_social_tiktok_access_token` | TikTok Access Token | string |  | social / credentials | secret, masked |
| `presshub_social_tiktok_open_id` | TikTok Creator Open ID | string |  | social / credentials |  |
| `presshub_social_youtube_client_id` | YouTube OAuth Client ID | string |  | social / credentials |  |
| `presshub_social_youtube_client_secret` | YouTube OAuth Client Secret | string |  | social / credentials | secret, masked |
| `presshub_ai_approval_mailbox_host` | Approval mailbox IMAP host | string |  | ai / briefing | was: Incoming Mail Server (IMAP) |
| `presshub_ai_approval_mailbox_port` | Approval mailbox IMAP port | integer | port | ai / briefing | was: Port |
| `presshub_ai_approval_mailbox_encryption` | Approval mailbox encryption | string |  | ai / briefing | was: Incoming Mail Server (IMAP) |
| `presshub_ai_approval_mailbox_verify_ssl` | Verify the approval mailbox certificate | integer |  | ai / briefing | checkbox, was: Incoming Mail Server (IMAP) |
| `presshub_ai_approval_mailbox_username` | Approval mailbox username | string |  | ai / briefing |  |
| `presshub_ai_approval_mailbox_password` | Approval mailbox password | string |  | ai / briefing | secret, masked |
| `presshub_ai_remove_approval_mailbox_password` | Remove approval mailbox password | string |  | ai / briefing | not shown on screen, removes `presshub_ai_approval_mailbox_password` |
| `presshub_ai_approval_mailbox_timeout` | Approval mailbox connection timeout | integer | seconds | ai / briefing |  |
| `presshub_ai_approval_mailbox_smtp_host` | Approval mailbox SMTP host | string |  | ai / briefing |  |
| `presshub_ai_approval_mailbox_smtp_port` | Approval mailbox SMTP port | integer | port | ai / briefing |  |
| `presshub_ai_approval_mailbox_smtp_encryption` | Approval mailbox SMTP encryption | string |  | ai / briefing |  |
| `presshub_ai_approval_mailbox_sent_folder` | Approval mailbox Sent folder | string |  | ai / briefing |  |
| `presshub_ai_research_academic_contact_email` | Academic search contact email | string |  | ai / briefing |  |
| `presshub_ai_research_academic_openalex_api_key` | OpenAlex API key | string |  | ai / briefing | secret, masked |
| `presshub_ai_remove_research_academic_openalex_api_key` | Remove OpenAlex API key | string |  | ai / briefing | not shown on screen, removes `presshub_ai_research_academic_openalex_api_key` |

## AI models (`ai-models`, 79)

| Option | Label | Type | Unit | Stored as | Notes |
|---|---|---|---|---|---|
| `presshub_ai_briefing_tts_model` | Voice Generation AI Model | string |  | ai / briefing |  |
| `presshub_ai_briefing_tts_timeout` | Speech AI timeout (s) | integer | s | ai / briefing | was: Speech AI Timeout (seconds) |
| `presshub_ai_image_prompt_provider` | Article Analysis AI Provider | string |  | ai / images |  |
| `presshub_ai_image_prompt_model` | Article Analysis Model Override | string |  | ai / images |  |
| `presshub_ai_image_generation_provider` | Image Generation AI Provider | string |  | ai / images |  |
| `presshub_ai_coauthor_provider` | Active Co-Author Provider | string |  | ai / coauthor |  |
| `presshub_ai_coauthor_model` | Co-Author model override | string |  | ai / coauthor | was: Custom Model Override |
| `presshub_ai_coauthor_temperature` | Co-Author temperature | number | ratio | ai / coauthor | was: Sampling Temperature |
| `presshub_ai_coauthor_max_tokens` | Co-Author maximum output tokens | integer | tokens | ai / coauthor | was: Maximum Output Tokens |
| `presshub_ai_coauthor_timeout` | Co-Author timeout (s) | integer | s | ai / coauthor | was: Request Timeout (seconds) |
| `presshub_ai_qa_provider` | Editorial QA provider | string |  | ai / coauthor |  |
| `presshub_ai_qa_model` | Editorial QA model | string |  | ai / coauthor |  |
| `presshub_ai_daily_dossier_provider` | Daily dossier provider | string |  | ai / briefing |  |
| `presshub_ai_daily_dossier_model` | Daily dossier model | string |  | ai / briefing |  |
| `presshub_ai_copilot_provider` | Active Copilot Provider | string |  | ai / copilot |  |
| `presshub_ai_copilot_model` | Copilot model override | string |  | ai / copilot | was: Custom Model Override |
| `presshub_ai_copilot_temperature` | Copilot temperature | number | ratio | ai / copilot | was: Sampling Temperature |
| `presshub_ai_copilot_max_tokens` | Copilot maximum output tokens | integer | tokens | ai / copilot | was: Maximum Output Tokens |
| `presshub_ai_copilot_timeout` | Copilot timeout (s) | integer | s | ai / copilot | was: Request Timeout (seconds) |
| `presshub_ai_briefing_text_provider` | Curator AI Provider | string |  | ai / briefing |  |
| `presshub_ai_briefing_text_model` | Curator Model Override | string |  | ai / briefing |  |
| `presshub_ai_briefing_text_temperature` | Curator temperature | number | ratio | ai / briefing | was: Briefing text temperature |
| `presshub_ai_briefing_text_max_tokens` | Curator Maximum Output Tokens | integer | tokens | ai / briefing |  |
| `presshub_ai_briefing_text_timeout` | Curator timeout (s) | integer | s | ai / briefing | was: Briefing text timeout |
| `presshub_ai_briefing_podcast_provider` | Scriptwriter AI Provider | string |  | ai / briefing |  |
| `presshub_ai_briefing_podcast_model` | Scriptwriter Model Override | string |  | ai / briefing |  |
| `presshub_ai_briefing_podcast_temperature` | Scriptwriter temperature | number | ratio | ai / briefing | was: Briefing podcast temperature |
| `presshub_ai_briefing_podcast_max_tokens` | Scriptwriter Maximum Output Tokens | integer | tokens | ai / briefing |  |
| `presshub_ai_briefing_podcast_timeout` | Scriptwriter timeout (s) | integer | s | ai / briefing | was: Briefing podcast timeout |
| `presshub_ai_briefing_podcast_tts_provider` | Speech AI Provider (logosAI) | string |  | ai / briefing |  |
| `presshub_ai_briefing_memory_provider` | Memory Model Provider | string |  | ai / knowledge |  |
| `presshub_ai_briefing_memory_model` | Memory Model Override | string |  | ai / knowledge |  |
| `presshub_social_ai_provider` | AI Provider | string |  | social / ai |  |
| `presshub_social_ai_model` | Model Override | string |  | social / ai |  |
| `presshub_social_ai_temperature` | Temperature | string |  | social / ai |  |
| `presshub_social_ai_max_tokens` | Social copy maximum tokens | integer | tokens | social / ai | was: Max Tokens |
| `presshub_social_ai_timeout` | Social copy timeout (s) | integer | s | social / ai | was: Request Timeout |
| `presshub_social_tiktok_shorts_music_model` | Music Model | string |  | social / shorts | needs `presshub_social_tiktok_shorts_music_enabled` on |
| `presshub_ai_gemini_flex_tasks` | Tasks on Gemini Flex | array |  | ai / copilot | was: Flex; service tier; cheaper Gemini; lower cost |
| `presshub_ai_gemini_flex_wait` | Flex wait (s) | integer | s | ai / copilot |  |
| `presshub_ai_gemini_batch_tasks` | Tasks on Gemini Batch | array |  | ai / copilot | was: Batch; batch mode; service tier; cheaper Gemini; lower cost |
| `presshub_ai_gemini_batch_wait` | Batch wait (s) | integer | s | ai / copilot |  |
| `presshub_ai_journalist_editor_provider` | Journalist Editor provider | string |  | ai / briefing |  |
| `presshub_ai_journalist_editor_model` | Journalist Editor model | string |  | ai / briefing |  |
| `presshub_ai_journalist_researcher_provider` | Journalist Researcher provider | string |  | ai / briefing |  |
| `presshub_ai_journalist_researcher_model` | Journalist Researcher model | string |  | ai / briefing |  |
| `presshub_ai_journalist_investigator_provider` | Journalist Investigator provider | string |  | ai / briefing |  |
| `presshub_ai_journalist_investigator_model` | Journalist Investigator model | string |  | ai / briefing |  |
| `presshub_ai_journalist_writer_provider` | Journalist Writer provider | string |  | ai / briefing |  |
| `presshub_ai_journalist_writer_model` | Journalist Writer model | string |  | ai / briefing |  |
| `presshub_ai_journalist_fact_checker_provider` | Journalist Fact-Checker provider | string |  | ai / briefing |  |
| `presshub_ai_journalist_fact_checker_model` | Journalist Fact-Checker model | string |  | ai / briefing |  |
| `presshub_ai_journalist_copy_editor_provider` | Journalist Copy Editor provider | string |  | ai / briefing |  |
| `presshub_ai_journalist_copy_editor_model` | Journalist Copy Editor model | string |  | ai / briefing |  |
| `presshub_ai_journalist_legal_reviewer_provider` | Journalist Legal Reviewer provider | string |  | ai / briefing |  |
| `presshub_ai_journalist_legal_reviewer_model` | Journalist Legal Reviewer model | string |  | ai / briefing |  |
| `presshub_ai_journalist_seo_editor_provider` | Journalist SEO Editor provider | string |  | ai / briefing |  |
| `presshub_ai_journalist_seo_editor_model` | Journalist SEO Editor model | string |  | ai / briefing |  |
| `presshub_ai_research_orchestrator_provider` | Research orchestrator provider | string |  | ai / briefing |  |
| `presshub_ai_research_orchestrator_model` | Research orchestrator model | string |  | ai / briefing |  |
| `presshub_ai_research_orchestrator_temperature` | Research orchestrator temperature | number | ratio | ai / briefing |  |
| `presshub_ai_research_orchestrator_max_tokens` | Research orchestrator maximum output tokens | integer | tokens | ai / briefing |  |
| `presshub_ai_research_orchestrator_timeout` | Research orchestrator timeout (s) | integer | s | ai / briefing |  |
| `presshub_ai_research_search_deepseek_provider` | DeepSeek search provider | string |  | ai / briefing |  |
| `presshub_ai_research_search_deepseek_model` | DeepSeek search model | string |  | ai / briefing |  |
| `presshub_ai_research_search_deepseek_timeout` | DeepSeek search timeout (s) | integer | s | ai / briefing |  |
| `presshub_ai_research_pdf_provider` | PDF reader provider | string |  | ai / briefing |  |
| `presshub_ai_research_pdf_model` | PDF reader model | string |  | ai / briefing |  |
| `presshub_ai_research_pdf_temperature` | PDF reader temperature | number | ratio | ai / briefing |  |
| `presshub_ai_research_pdf_max_tokens` | PDF reader maximum output tokens | integer | tokens | ai / briefing |  |
| `presshub_ai_research_pdf_timeout` | PDF reader timeout (s) | integer | s | ai / briefing |  |
| `presshub_ai_research_search_provider` | Web research provider | string |  | ai / briefing |  |
| `presshub_ai_research_search_model` | Web research model | string |  | ai / briefing |  |
| `presshub_ai_research_search_timeout` | Web research timeout (s) | integer | s | ai / briefing |  |
| `presshub_ai_research_writer_provider` | Research writer provider | string |  | ai / briefing |  |
| `presshub_ai_research_writer_model` | Research writer model | string |  | ai / briefing |  |
| `presshub_ai_research_writer_temperature` | Research writer temperature | number | ratio | ai / briefing |  |
| `presshub_ai_research_writer_max_tokens` | Research writer maximum output tokens | integer | tokens | ai / briefing |  |
| `presshub_ai_research_writer_timeout` | Research writer timeout (s) | integer | s | ai / briefing |  |

## Writing & QA (`writing-qa`, 32)

| Option | Label | Type | Unit | Stored as | Notes |
|---|---|---|---|---|---|
| `presshub_ai_fetch_urls` | Fetch source URLs before prompting | boolean |  | ai / coauthor | checkbox, was: Fetch and extract source URLs server-side before prompting (recommended — models cannot browse web pages). |
| `presshub_ai_briefing_image_template` | Morning briefing image template | string |  | ai / images | was: Text briefing image template |
| `presshub_ai_briefing_noon_image_template` | Noon briefing image template | string |  | ai / images |  |
| `presshub_ai_briefing_podcast_image_template` | Morning podcast image template | string |  | ai / images | was: Podcast image template |
| `presshub_ai_briefing_noon_podcast_image_template` | Noon podcast image template | string |  | ai / images |  |
| `presshub_ai_social_trending_image_template` | Trending in Cyprus image template | string |  | ai / images |  |
| `presshub_ai_light_story_image_template` | Daily light story image template | string |  | ai / images |  |
| `presshub_ai_research_article_image_template` | Research articles image template | string |  | ai / images |  |
| `presshub_ai_image_feature_enabled` | Generate featured images | integer |  | ai / images | checkbox, was: Enable Feature |
| `presshub_ai_image_aspect_ratio` | Default Aspect Ratio | string |  | ai / images |  |
| `presshub_ai_image_analysis_prompt` | Article Analysis Prompt Template | string |  | ai / images |  |
| `presshub_ai_image_metadata_enabled` | AI Image Metadata | integer |  | ai / coauthor | checkbox |
| `presshub_ai_seo_auto_enabled` | Automatic Tags & SEO | integer |  | ai / coauthor | checkbox |
| `presshub_ai_briefing_seo_enhance_enabled` | Daily Briefing SEO Structure | integer |  | ai / coauthor | checkbox |
| `presshub_ai_seo_max_tags` | Tags per post | integer | tags | ai / coauthor | was: Maximum Tags per Post |
| `presshub_ai_seo_review_enabled` | SEO check at the QA gate | integer |  | ai / coauthor | checkbox, was: SEO Score in Editorial Review |
| `presshub_ai_coauthor_max_source_chars` | Max Source Material Characters | integer | characters | ai / coauthor |  |
| `presshub_ai_qa_enabled` | Enable QA Review System | integer |  | ai / coauthor | checkbox |
| `presshub_ai_qa_include_briefings` | Include Daily Briefings | integer |  | ai / coauthor | checkbox |
| `presshub_ai_qa_check_editors` | Check posts editors publish | integer |  | ai / coauthor | checkbox |
| `presshub_ai_qa_include_podcasts` | Include Daily Briefing podcasts | integer |  | ai / coauthor | checkbox |
| `presshub_ai_qa_include_trending` | Include the Trending roundup | integer |  | ai / coauthor | checkbox |
| `presshub_ai_qa_min_score` | Minimum editorial score | integer | points | ai / coauthor | was: Minimum Passing Score; Minimum passing QA score |
| `presshub_ai_gate_release_sweep_max_attempts` | Maximum gate release attempts | integer | attempts | ai / coauthor |  |
| `presshub_ai_gate_release_sweep_backoff_min` | Wait between gate release attempts | integer | minutes | ai / coauthor |  |
| `presshub_ai_qa_notify_editor` | Notify Editor on Failures | integer |  | ai / coauthor | checkbox |
| `presshub_ai_qa_editor_email` | Editor Notification Email | string |  | ai / coauthor |  |
| `presshub_ai_qa_article_prompt` | Article QA Review Prompt Template | string |  | ai / coauthor |  |
| `presshub_ai_qa_legal_action` | When the legal check fails | string |  | ai / coauthor |  |
| `presshub_ai_qa_legal_fail_risk` | Legal risk that fails the check | string |  | ai / coauthor |  |
| `presshub_ai_qa_seo_action` | When the SEO check fails | string |  | ai / coauthor | needs `presshub_ai_seo_review_enabled` on |
| `presshub_ai_qa_seo_min_score` | Minimum SEO score | integer | points | ai / coauthor | needs `presshub_ai_seo_review_enabled` on |

## Daily Briefing (`daily-briefing`, 148)

| Option | Label | Type | Unit | Stored as | Notes |
|---|---|---|---|---|---|
| `presshub_ai_briefing_sources` | News Source URLs | array |  | ai / briefing |  |
| `presshub_ai_briefing_schedule_enabled` | Enable Scheduled Briefing Hub | integer |  | ai / briefing | checkbox |
| `presshub_ai_briefing_harvest_time` | Morning Harvest Time | string |  | ai / briefing | needs `presshub_ai_briefing_schedule_enabled` on |
| `presshub_ai_briefing_generation_time` | Generation Trigger Time | string |  | ai / briefing | needs `presshub_ai_briefing_schedule_enabled` on |
| `presshub_ai_briefing_noon_schedule_enabled` | Enable Noon Briefing Schedule | integer |  | ai / briefing | checkbox |
| `presshub_ai_briefing_noon_harvest_time` | Noon Harvest Time | string |  | ai / briefing | needs `presshub_ai_briefing_noon_schedule_enabled` on |
| `presshub_ai_briefing_noon_generation_time` | Noon Generation Time | string |  | ai / briefing | needs `presshub_ai_briefing_noon_schedule_enabled` on |
| `presshub_ai_press_inbox_enabled` | Read Press Release Inbox | string |  | ai / briefing | checkbox |
| `presshub_ai_press_inbox_folder` | Folders | string |  | ai / briefing | needs `presshub_ai_press_inbox_enabled` on |
| `presshub_ai_press_inbox_processed_folder` | Move used emails to | string |  | ai / briefing | needs `presshub_ai_press_inbox_enabled` on |
| `presshub_ai_press_inbox_allowed_senders` | Allowed Senders | string |  | ai / briefing | needs `presshub_ai_press_inbox_enabled` on |
| `presshub_ai_press_inbox_max_messages` | Press releases per harvest | integer | messages | ai / briefing | needs `presshub_ai_press_inbox_enabled` on, was: Inbox Limits |
| `presshub_ai_press_inbox_max_age_hours` | Oldest press release read (h) | integer | h | ai / briefing | needs `presshub_ai_press_inbox_enabled` on, was: Inbox Limits |
| `presshub_ai_press_inbox_max_attachment_mb` | Largest attachment read (MB) | integer | MB | ai / briefing | needs `presshub_ai_press_inbox_enabled` on, was: Inbox Limits |
| `presshub_ai_press_inbox_extract_attachments` | Read press release attachments | string |  | ai / briefing | checkbox, needs `presshub_ai_press_inbox_enabled` on, was: Inbox Limits |
| `presshub_ai_harvest_time_budget` | Harvest time budget (s) | integer | s | ai / briefing | was: Harvest Execution Time Budget (seconds) |
| `presshub_ai_dossier_enabled` | Daily dossier | integer |  | ai / briefing | checkbox |
| `presshub_ai_memory_bridge_mission` | What long-term memory keeps | string |  | ai / briefing | needs `presshub_ai_memory_bridge_enabled` on |
| `presshub_ai_memory_bridge_enabled` | Long-term memory (Hindsight) | integer |  | ai / briefing | checkbox, needs `presshub_ai_dossier_enabled` on |
| `presshub_ai_dossier_update_minutes` | Dossier update interval (minutes) | integer | minutes | ai / briefing | needs `presshub_ai_dossier_enabled` on |
| `presshub_ai_dossier_max_items` | Dossier items per update | integer | items | ai / briefing | needs `presshub_ai_dossier_enabled` on |
| `presshub_ai_dossier_max_chars_per_item` | Dossier characters per item | integer | characters | ai / briefing | needs `presshub_ai_dossier_enabled` on |
| `presshub_ai_dossier_prompt_chars` | Dossier characters for podcast and shorts | integer | characters | ai / briefing | needs `presshub_ai_dossier_enabled` on |
| `presshub_ai_curation_max_articles` | Articles sent to the curator | integer | articles | ai / briefing | was: Maximum Articles Sent to Curation LLM |
| `presshub_ai_curation_max_chars_per_article` | Characters per article sent to the curator | integer | characters | ai / briefing | was: Maximum Characters per Article (Curation) |
| `presshub_ai_briefing_text_preset` | Text Instruction Preset | string |  | ai / briefing |  |
| `presshub_ai_briefing_podcast_preset` | Podcast dialogue preset | string |  | ai / briefing | was: Podcast Dialogue Preset |
| `presshub_ai_briefing_target_duration` | Target Podcast Duration | string |  | ai / briefing |  |
| `presshub_ai_briefing_host_count` | Podcast presenters | integer | presenters | ai / briefing | was: Podcast Presenters Count |
| `presshub_ai_briefing_host_female` | Presenter 1 Name | string |  | ai / briefing |  |
| `presshub_ai_briefing_host_male` | Presenter 2 Name | string |  | ai / briefing |  |
| `presshub_ai_briefing_host_tertiary` | Presenter 3 Name | string |  | ai / briefing |  |
| `presshub_ai_briefing_voice_female` | Presenter 1 Voice (TTS) | string |  | ai / briefing |  |
| `presshub_ai_briefing_voice_male` | Presenter 2 Voice (TTS) | string |  | ai / briefing |  |
| `presshub_ai_briefing_voice_tertiary` | Presenter 3 Voice (TTS) | string |  | ai / briefing |  |
| `presshub_ai_briefing_podcast_languages` | Podcast languages | array |  | ai / briefing | was: English podcast; Turkish podcast; translation; Türkçe |
| `presshub_ai_briefing_podcast_language_notes` | Translator's notes | array |  | ai / briefing | was: glossary; place names |
| `presshub_ai_briefing_podcast_language_voices` | Voices per language | array |  | ai / briefing |  |
| `presshub_ai_briefing_audio_split_by_topic` | Split Audio Synthesis by Topic | integer |  | ai / briefing | checkbox |
| `presshub_ai_briefing_audio_transition_sfx` | Topic Transition SFX | string |  | ai / briefing |  |
| `presshub_ai_briefing_audio_intro_sfx` | Podcast Intro SFX | string |  | ai / briefing |  |
| `presshub_ai_briefing_audio_outro_sfx` | Podcast Outro SFX | string |  | ai / briefing |  |
| `presshub_ai_podcast_mp3_enabled` | Podcast MP3 files | integer |  | ai / briefing | checkbox |
| `presshub_ai_podcast_mp3_bitrate` | Podcast MP3 bitrate | integer | kbps | ai / briefing | needs `presshub_ai_podcast_mp3_enabled` on |
| `presshub_ai_briefing_voice_speed` | Podcast speaking rate (×) | number | × | ai / briefing | was: Speaking Rate / Speed |
| `presshub_ai_briefing_voice_pitch` | Podcast voice pitch (semitones) | number | semitones | ai / briefing | was: Voice Pitch Tuning |
| `presshub_ai_briefing_tts_style` | Speaking Delivery Style (logosAI) | string |  | ai / briefing |  |
| `presshub_ai_briefing_tts_custom_style` | Custom Speaking Style Prompt | string |  | ai / briefing |  |
| `presshub_ai_briefing_tts_payload_mode` | Gemini Speech Payload Structure | string |  | ai / briefing |  |
| `presshub_ai_briefing_tts_system_instruction` | Gemini Speech System Instruction | string |  | ai / briefing |  |
| `presshub_ai_tts_pronunciations` | Pronunciation list | string |  | ai / briefing | was: Pronunciation dictionary; TTS pronunciation |
| `presshub_ai_briefing_tts_turn_pause_ms` | Turn Pause Duration (ms) | integer | ms | ai / briefing |  |
| `presshub_ai_briefing_tts_topic_pause_ms` | Topic Transition Pause (ms) | integer | ms | ai / briefing |  |
| `presshub_ai_briefing_tts_request_delay_ms` | Inter-Turn Throttle Delay (ms) | integer | ms | ai / briefing |  |
| `presshub_ai_briefing_tts_request_mode` | Speech requests per episode | string |  | ai / briefing | was: speech quota; TTS requests; multi-speaker |
| `presshub_ai_briefing_tts_request_max_chars` | Longest joined speech request (characters) | integer | characters | ai / briefing |  |
| `presshub_ai_briefing_tts_max_retries` | Speech API Max Retries (429/5xx) | integer | retries | ai / briefing |  |
| `presshub_ai_briefing_tts_retry_backoff_ms` | Speech API Retry Backoff (ms) | integer | ms | ai / briefing |  |
| `presshub_ai_briefing_tts_requests_per_minute` | Speech API Requests per Minute | integer | requests/min | ai / briefing |  |
| `presshub_ai_briefing_tts_max_retry_wait_ms` | Speech API Max Retry Wait (ms) | integer | ms | ai / briefing |  |
| `presshub_ai_briefing_tts_cron_retry_delay_min` | Scheduled Synthesis Retry Delay (min) | integer | min | ai / briefing |  |
| `presshub_ai_briefing_text_category` | Text Briefing Category | integer | category ID | ai / briefing |  |
| `presshub_ai_briefing_podcast_category` | Podcast Category | integer | category ID | ai / briefing |  |
| `presshub_ai_briefing_text_status` | Text Post Status | string |  | ai / briefing |  |
| `presshub_ai_briefing_text_title_prefix` | Text Story Title Prefix | string |  | ai / briefing |  |
| `presshub_ai_briefing_text_title_date_format` | Text Story Title Date Format | string |  | ai / briefing |  |
| `presshub_ai_briefing_noon_text_title_prefix` | Noon Text Story Title Prefix | string |  | ai / briefing |  |
| `presshub_ai_briefing_podcast_title_prefix` | Morning Podcast Title Prefix | string |  | ai / briefing |  |
| `presshub_ai_briefing_noon_podcast_title_prefix` | Noon Podcast Title Prefix | string |  | ai / briefing |  |
| `presshub_ai_briefing_featured_image_ids_morning` | Morning Featured Image Pool | string |  | ai / briefing |  |
| `presshub_ai_briefing_featured_image_ids_noon` | Noon Featured Image Pool | string |  | ai / briefing |  |
| `presshub_ai_briefing_featured_image_source` | Text Briefing Featured Image Source | string |  | ai / briefing |  |
| `presshub_ai_briefing_podcast_featured_image_source` | Podcast Featured Image Source | string |  | ai / briefing |  |
| `presshub_ai_briefing_podcast_include_text` | Include transcript in podcast post | integer |  | ai / briefing | checkbox, was: Include Transcript in Podcast Post |
| `presshub_ai_briefing_podcast_status` | Podcast Post Status | string |  | ai / briefing |  |
| `presshub_ai_briefing_text_prompt` | Curator System Prompt | string |  | ai / briefing |  |
| `presshub_ai_qa_briefing_prompt` | Daily Briefing QA Review Prompt Template | string |  | ai / briefing |  |
| `presshub_ai_briefing_podcast_style` | Active Dialogue Style | string |  | ai / briefing |  |
| `presshub_ai_briefing_podcast_prompt_1_default_greek_chat` | Briefing podcast prompt 1 default greek chat | string |  | ai / briefing |  |
| `presshub_ai_briefing_podcast_prompt_2_default_greek_chat` | Briefing podcast prompt 2 default greek chat | string |  | ai / briefing |  |
| `presshub_ai_briefing_podcast_prompt_3_default_greek_chat` | Briefing podcast prompt 3 default greek chat | string |  | ai / briefing |  |
| `presshub_ai_briefing_podcast_prompt_1_bbc_broadcasting_standards` | Briefing podcast prompt 1 bbc broadcasting standards | string |  | ai / briefing |  |
| `presshub_ai_briefing_podcast_prompt_2_bbc_broadcasting_standards` | Briefing podcast prompt 2 bbc broadcasting standards | string |  | ai / briefing |  |
| `presshub_ai_briefing_podcast_prompt_3_bbc_broadcasting_standards` | Briefing podcast prompt 3 bbc broadcasting standards | string |  | ai / briefing |  |
| `presshub_ai_briefing_podcast_prompt_1_conversational_news_reporting` | Briefing podcast prompt 1 conversational news reporting | string |  | ai / briefing |  |
| `presshub_ai_briefing_podcast_prompt_2_conversational_news_reporting` | Briefing podcast prompt 2 conversational news reporting | string |  | ai / briefing |  |
| `presshub_ai_briefing_podcast_prompt_3_conversational_news_reporting` | Briefing podcast prompt 3 conversational news reporting | string |  | ai / briefing |  |
| `presshub_ai_podcast_show_notes_enabled` | Podcast show notes | integer |  | ai / briefing | checkbox |
| `presshub_ai_podcast_lead_enabled` | Podcast lead story text | integer |  | ai / briefing | checkbox |
| `presshub_ai_journalist_team_max_human_questions` | Questions to human editors per article (guidance) | integer | questions | ai / briefing |  |
| `presshub_ai_journalist_team_human_answer_wait_min` | Wait for a human answer | integer | minutes | ai / briefing |  |
| `presshub_ai_journalist_team_approval_wait_hours` | Approval wait | integer | hours | ai / briefing |  |
| `presshub_ai_research_articles_enabled` | Enable daily research articles | integer |  | ai / briefing | checkbox |
| `presshub_ai_research_ai_note_enabled` | AI-assistance note on research articles | integer |  | ai / briefing | checkbox |
| `presshub_ai_research_ai_note_template` | AI-assistance note template | string |  | ai / briefing |  |
| `presshub_ai_research_ai_note_page_id` | AI-use page | integer | page | ai / briefing |  |
| `presshub_ai_research_correction_notice_template` | Correction notice template | string |  | ai / briefing |  |
| `presshub_ai_research_update_notice_template` | Update notice template | string |  | ai / briefing |  |
| `presshub_ai_research_trigger_fallback_min` | Run without the podcast after (minutes) | integer | minutes | ai / briefing |  |
| `presshub_ai_research_articles_category` | Research article category | integer | category ID | ai / briefing |  |
| `presshub_ai_research_articles_stagger_min` | Publish spacing (minutes) | integer | minutes | ai / briefing |  |
| `presshub_ai_approval_mailbox_enabled` | Read approval replies from the approval mailbox | integer |  | ai / briefing | checkbox |
| `presshub_ai_approval_mailbox_folder` | Approval mailbox folder | string |  | ai / briefing |  |
| `presshub_ai_approval_mailbox_processed_folder` | Move handled approval replies to | string |  | ai / briefing |  |
| `presshub_ai_approval_mailbox_max_messages` | Approval replies per check | integer | messages | ai / briefing |  |
| `presshub_ai_approval_mailbox_poll_minutes` | Approval email check interval | integer | minutes | ai / briefing |  |
| `presshub_ai_journalist_team_prompt_editor` | Editor instructions | string |  | ai / briefing |  |
| `presshub_ai_journalist_team_prompt_researcher` | Researcher instructions | string |  | ai / briefing |  |
| `presshub_ai_journalist_team_prompt_investigator` | Investigator instructions | string |  | ai / briefing |  |
| `presshub_ai_journalist_team_prompt_writer` | Writer instructions | string |  | ai / briefing |  |
| `presshub_ai_journalist_team_prompt_fact_checker` | Fact-Checker instructions | string |  | ai / briefing |  |
| `presshub_ai_journalist_team_prompt_copy_editor` | Copy Editor instructions | string |  | ai / briefing |  |
| `presshub_ai_journalist_team_prompt_legal_reviewer` | Legal Reviewer instructions | string |  | ai / briefing |  |
| `presshub_ai_journalist_team_prompt_seo_editor` | SEO Editor instructions | string |  | ai / briefing |  |
| `presshub_ai_research_search_mode` | Web search provider | string |  | ai / briefing |  |
| `presshub_ai_research_max_queries_per_topic` | Search query guidance per topic | integer | queries | ai / briefing |  |
| `presshub_ai_research_orchestrator_max_turns_per_article` | Orchestrator turns per article | integer | turns | ai / briefing |  |
| `presshub_ai_research_orchestrator_max_turns_per_round` | Orchestrator turns per approval round | integer | turns | ai / briefing |  |
| `presshub_ai_research_max_cost_per_article` | Orchestrator estimated cost limit per article (USD) | number | USD | ai / briefing |  |
| `presshub_ai_research_max_cost_per_day` | Orchestrator estimated cost limit per day (USD) | number | USD | ai / briefing |  |
| `presshub_ai_research_academic_search_enabled` | Academic search | integer |  | ai / briefing | checkbox |
| `presshub_ai_research_round_max_searches` | Search guidance per approval round | integer | searches | ai / briefing |  |
| `presshub_ai_research_round_max_loops` | Maximum revision loops per approval round | integer | loops | ai / briefing |  |
| `presshub_ai_research_approvers` | Research approvers | array |  | ai / briefing |  |
| `presshub_ai_research_max_sources_per_topic` | Source guidance per topic | integer | sources | ai / briefing |  |
| `presshub_ai_research_search_languages` | Preferred web search languages | array |  | ai / briefing |  |
| `presshub_ai_research_extra_search_languages` | Encourage other relevant languages | integer |  | ai / briefing | checkbox |
| `presshub_ai_research_max_sources_per_website` | Source guidance per website | integer | sources | ai / briefing |  |
| `presshub_ai_research_min_source_languages` | Preferred source languages per topic | integer | languages | ai / briefing |  |
| `presshub_ai_research_deepseek_fetch_top` | Full pages fetched per language (DeepSeek Search API only) | integer | pages | ai / briefing |  |
| `presshub_ai_research_search_routing` | Web search routing | string |  | ai / briefing |  |
| `presshub_ai_research_pdf_max_bytes` | Largest PDF read (bytes) | integer | bytes | ai / briefing |  |
| `presshub_ai_research_pdf_max_pages` | Most PDF pages read | integer | pages | ai / briefing |  |
| `presshub_ai_research_articles_count` | Research articles per day (guidance) | integer | articles | ai / briefing |  |
| `presshub_ai_research_articles_dedup_days` | Repeat-window guidance for research topics (days) | integer | days | ai / briefing |  |
| `presshub_ai_research_articles_min_words` | Preferred article minimum length (words) | integer | words | ai / briefing |  |
| `presshub_ai_research_articles_max_words` | Preferred article maximum length (words) | integer | words | ai / briefing |  |
| `presshub_ai_research_topic_prompt` | Topic chooser instructions | string |  | ai / briefing |  |
| `presshub_ai_research_principles` | Editorial principles | string |  | ai / briefing |  |
| `presshub_ai_research_principles_max_chars` | Principles characters sent to the Orchestrator | integer | characters | ai / briefing |  |
| `presshub_ai_research_principles_review_chars` | Article characters reviewed against the principles | integer | characters | ai / briefing |  |
| `presshub_ai_research_lessons_max_count` | Accepted lessons sent to the Orchestrator | integer | lessons | ai / briefing |  |
| `presshub_ai_research_lessons_max_chars` | Lesson characters sent to the Orchestrator | integer | characters | ai / briefing |  |
| `presshub_ai_research_memory_wait_min` | Wait for memory and social search (minutes) | integer | minutes | ai / briefing |  |
| `presshub_ai_research_live_enabled` | Enable ongoing developing research stories | boolean |  | ai / briefing | checkbox |
| `presshub_ai_research_live_default_interval_hours` | Default update check interval (hours) | integer | hours | ai / briefing | needs `presshub_ai_research_live_enabled` on |
| `presshub_ai_research_live_max_active` | Maximum active ongoing stories | integer | stories | ai / briefing | needs `presshub_ai_research_live_enabled` on |
| `presshub_ai_research_live_auto_pause_idle_checks` | Auto-pause after idle checks | integer | checks | ai / briefing | needs `presshub_ai_research_live_enabled` on |

## Editorial knowledge (`editorial-knowledge`, 18)

| Option | Label | Type | Unit | Stored as | Notes |
|---|---|---|---|---|---|
| `presshub_ai_memory_enabled` | Enable Editorial Memory | integer |  | ai / knowledge | checkbox |
| `presshub_ai_memory_daily_days` | Recent Memory Window (days) | integer | days | ai / knowledge | needs `presshub_ai_memory_enabled` on |
| `presshub_ai_memory_background_days` | Background Memory Window (days) | integer | days | ai / knowledge | needs `presshub_ai_memory_enabled` on |
| `presshub_ai_memory_briefing_budget_chars` | Briefing Memory Budget (chars) | integer | characters | ai / knowledge | needs `presshub_ai_memory_enabled` on |
| `presshub_ai_memory_podcast_budget_chars` | Podcast Memory Budget (chars) | integer | characters | ai / knowledge | needs `presshub_ai_memory_enabled` on |
| `presshub_ai_policy_fiches_enabled` | Policy fiches in AI calls | integer |  | ai / knowledge | checkbox, needs `presshub_ai_memory_enabled` on |
| `presshub_ai_stakeholders_enabled` | People fiches in AI calls | integer |  | ai / knowledge | checkbox, needs `presshub_ai_memory_enabled` on |
| `presshub_ai_claim_check_enabled` | Claim checks in curation | integer |  | ai / knowledge | checkbox |
| `presshub_ai_fact_checks_enabled` | Fact checks in AI calls | integer |  | ai / knowledge | checkbox, needs `presshub_ai_memory_enabled` on |
| `presshub_ai_fact_check_days` | Fact checks kept for (days) | integer | days | ai / knowledge | needs `presshub_ai_fact_checks_enabled` on |
| `presshub_ai_pool_cleanup_enabled` | Clean the article pool | integer |  | ai / knowledge | checkbox |
| `presshub_ai_pool_max_age_hours` | Oldest article kept (h) | integer | h | ai / knowledge | needs `presshub_ai_pool_cleanup_enabled` on |
| `presshub_ai_pool_duplicate_similarity` | Duplicate similarity (0.1–1) | number | ratio | ai / knowledge | needs `presshub_ai_pool_cleanup_enabled` on |
| `presshub_ai_policy_fiches_budgets` | Policy fiche context per AI task (characters) | array | characters | ai / knowledge |  |
| `presshub_ai_stakeholders_budgets` | People fiche context per AI task (characters) | array | characters | ai / knowledge |  |
| `presshub_ai_editorial_agenda_budgets` | Editorial agenda context per AI task (characters) | array | characters | ai / knowledge |  |
| `presshub_ai_fact_checks_budgets` | Fact check context per AI task (characters) | array | characters | ai / knowledge |  |
| `presshub_ai_corrections_budgets` | Corrections context per AI task (characters) | array | characters | ai / knowledge |  |

## Social publishing (`social-publishing`, 107)

| Option | Label | Type | Unit | Stored as | Notes |
|---|---|---|---|---|---|
| `presshub_social_auto_publish_enabled` | Auto-Publish on Post | boolean |  | social / general | checkbox |
| `presshub_social_enabled_platforms` | Active Platforms | array |  | social / general | checkbox |
| `presshub_social_story_repeat_hours` | Story Window | integer | hours | social / general |  |
| `presshub_social_story_max_posts` | Most Posts per Story per Platform | integer | posts | social / general |  |
| `presshub_social_copy_mode` | Copy Generation Mode | string |  | social / general |  |
| `presshub_social_engine_twitter` | Twitter Engine | string |  | social / general |  |
| `presshub_social_engine_facebook` | Facebook Engine | string |  | social / general |  |
| `presshub_social_engine_instagram` | Instagram Engine | string |  | social / general |  |
| `presshub_social_engine_tiktok` | Tiktok Engine | string |  | social / general |  |
| `presshub_social_max_attempts` | Max Retry Attempts | integer | attempts | social / queue |  |
| `presshub_social_dispatch_interval` | Dispatch interval (s) | integer | s | social / queue | was: Dispatch Interval |
| `presshub_social_batch_size` | Batch Size | integer | posts | social / queue |  |
| `presshub_social_retry_base_delay` | Retry base delay (s) | integer | s | social / queue | was: Retry Base Delay |
| `presshub_social_posting_hours_from` | Posting Hours: From | integer | hour | social / queue |  |
| `presshub_social_posting_hours_until` | Posting Hours: Until | integer | hour | social / queue |  |
| `presshub_social_posting_gap_minutes` | Gap Between Posts | integer | minutes | social / queue |  |
| `presshub_social_evening_story_hour` | Evening Story Post | integer | hour | social / queue |  |
| `presshub_social_twitter_max_chars` | X/Twitter Max Characters | integer | characters | social / general |  |
| `presshub_social_instagram_card_width` | Instagram card width (px) | integer | px | social / ai | was: Instagram Card Width |
| `presshub_social_instagram_card_height` | Instagram card height (px) | integer | px | social / ai | was: Instagram Card Height |
| `presshub_social_tiktok_video_width` | TikTok video width (px) | integer | px | social / ai | was: TikTok Video Width |
| `presshub_social_tiktok_video_height` | TikTok video height (px) | integer | px | social / ai | was: TikTok Video Height |
| `presshub_social_tiktok_video_duration` | TikTok video length (s) | integer | s | social / ai | was: TikTok Video Duration |
| `presshub_social_tiktok_narration_enabled` | TikTok Narration (TTS) | boolean |  | social / ai | checkbox |
| `presshub_social_tiktok_narration_outro` | TikTok Narration Outro | string |  | social / ai | needs `presshub_social_tiktok_narration_enabled` on |
| `presshub_social_tiktok_narration_voice` | TikTok Narration Voice | string |  | social / ai | needs `presshub_social_tiktok_narration_enabled` on |
| `presshub_social_post_images_enabled` | Generate Images for Posts | boolean |  | social / ai | checkbox |
| `presshub_social_post_images_twitter` | X / Twitter Images | integer | images | social / ai | needs `presshub_social_post_images_enabled` on |
| `presshub_social_post_images_facebook` | Facebook Images | integer | images | social / ai | needs `presshub_social_post_images_enabled` on |
| `presshub_social_post_images_instagram` | Instagram Image | integer | images | social / ai | needs `presshub_social_post_images_enabled` on |
| `presshub_social_post_images_tiktok` | TikTok Image | integer | images | social / ai | needs `presshub_social_post_images_enabled` on |
| `presshub_social_tiktok_shorts_enabled` | TikTok Shorts | boolean |  | social / shorts | checkbox |
| `presshub_social_instagram_shorts_enabled` | Instagram Reels (Shorts) | boolean |  | social / shorts | checkbox |
| `presshub_social_facebook_shorts_enabled` | Facebook Reels (Shorts) | boolean |  | social / shorts | checkbox |
| `presshub_social_twitter_shorts_enabled` | X Video Posts | boolean |  | social / shorts | checkbox |
| `presshub_social_tiktok_slides_enabled` | TikTok Photo Slides | boolean |  | social / shorts | checkbox |
| `presshub_social_youtube_shorts_enabled` | YouTube Shorts | boolean |  | social / shorts | checkbox |
| `presshub_social_youtube_podcast_enabled` | YouTube Podcast Episodes | boolean |  | social / shorts | checkbox |
| `presshub_social_youtube_episode_enhanced` | Episodes with Story Images and Captions | boolean |  | social / shorts | checkbox, needs `presshub_social_youtube_podcast_enabled` on |
| `presshub_social_youtube_episode_image_wait_minutes` | Wait for Story Images | integer | min | social / shorts | needs `presshub_social_youtube_episode_enhanced` on |
| `presshub_social_youtube_podcast_playlist_id` | Podcast Playlist ID | string |  | social / shorts | needs `presshub_social_youtube_podcast_enabled` on |
| `presshub_social_youtube_podcast_language_playlists` | English and Turkish Playlists | array |  | social / shorts | needs `presshub_social_youtube_podcast_enabled` on |
| `presshub_social_youtube_privacy_status` | YouTube Visibility | string |  | social / shorts |  |
| `presshub_social_youtube_category_id` | YouTube Category | integer | category ID | social / shorts |  |
| `presshub_social_tiktok_article_shorts_enabled` | Article Shorts | boolean |  | social / shorts | checkbox, needs `presshub_social_tiktok_shorts_enabled` or `presshub_social_instagram_shorts_enabled` or `presshub_social_facebook_shorts_enabled` or `presshub_social_twitter_shorts_enabled` or `presshub_social_youtube_shorts_enabled` or `presshub_social_tiktok_slides_enabled` on |
| `presshub_social_shorts_languages` | Shorts in Other Languages | array |  | social / shorts | needs `presshub_social_tiktok_shorts_enabled` or `presshub_social_instagram_shorts_enabled` or `presshub_social_facebook_shorts_enabled` or `presshub_social_twitter_shorts_enabled` or `presshub_social_youtube_shorts_enabled` on, was: English shorts; Turkish shorts; translated shorts; Türkçe |
| `presshub_social_shorts_language_platforms` | Platforms for Other Languages | array |  | social / shorts | needs `presshub_social_tiktok_shorts_enabled` or `presshub_social_instagram_shorts_enabled` or `presshub_social_facebook_shorts_enabled` or `presshub_social_twitter_shorts_enabled` or `presshub_social_youtube_shorts_enabled` on, was: Facebook languages; English on Facebook; Turkish on Facebook; languages per platform |
| `presshub_social_shorts_language_delay_minutes` | Time Before Each Language Version (min) | integer | min | social / shorts | needs `presshub_social_tiktok_shorts_enabled` or `presshub_social_instagram_shorts_enabled` or `presshub_social_facebook_shorts_enabled` or `presshub_social_twitter_shorts_enabled` or `presshub_social_youtube_shorts_enabled` on |
| `presshub_social_light_story_enabled` | Daily Light Story | boolean |  | social / shorts | checkbox, was: light story; feel-good story; good news; ελαφριά ιστορία |
| `presshub_social_light_story_hour` | Light Story Time (hour) | integer | hour | social / shorts | needs `presshub_social_light_story_enabled` on |
| `presshub_social_light_story_category` | Light Story Category | string |  | social / shorts | needs `presshub_social_light_story_enabled` on |
| `presshub_social_tiktok_shorts_count` | Shorts per Podcast | integer | shorts | social / shorts | needs `presshub_social_tiktok_shorts_enabled` or `presshub_social_instagram_shorts_enabled` or `presshub_social_facebook_shorts_enabled` or `presshub_social_twitter_shorts_enabled` or `presshub_social_youtube_shorts_enabled` or `presshub_social_tiktok_slides_enabled` on |
| `presshub_social_tiktok_shorts_format` | Podcast Shorts Format | string |  | social / shorts | needs `presshub_social_tiktok_shorts_enabled` or `presshub_social_instagram_shorts_enabled` or `presshub_social_facebook_shorts_enabled` or `presshub_social_twitter_shorts_enabled` or `presshub_social_youtube_shorts_enabled` on |
| `presshub_social_tiktok_brief_max_words` | Daily Brief Script Length | integer | words | social / shorts | needs `presshub_social_tiktok_shorts_enabled` or `presshub_social_instagram_shorts_enabled` or `presshub_social_facebook_shorts_enabled` or `presshub_social_twitter_shorts_enabled` or `presshub_social_youtube_shorts_enabled` on |
| `presshub_social_tiktok_full_podcast_enabled` | TikTok Full Podcast | boolean |  | social / shorts | checkbox, needs `presshub_social_tiktok_shorts_enabled` on |
| `presshub_social_tiktok_story_posts` | TikTok Story Posts | integer | posts | social / shorts | needs `presshub_social_tiktok_shorts_enabled` on |
| `presshub_social_tiktok_story_posts_format` | TikTok Story Post Format | string |  | social / shorts | needs `presshub_social_tiktok_shorts_enabled` on |
| `presshub_social_tiktok_slides_words` | Words per Photo Slide | integer | words | social / shorts | needs `presshub_social_tiktok_slides_enabled` on |
| `presshub_social_tiktok_slides_max` | Most Photo Slides per Post | integer | slides | social / shorts | needs `presshub_social_tiktok_slides_enabled` on |
| `presshub_social_tiktok_shorts_spacing_minutes` | Time between shorts (min) | integer | min | social / shorts | needs `presshub_social_tiktok_shorts_enabled` or `presshub_social_instagram_shorts_enabled` or `presshub_social_facebook_shorts_enabled` or `presshub_social_twitter_shorts_enabled` or `presshub_social_youtube_shorts_enabled` or `presshub_social_tiktok_slides_enabled` on, was: Time Between Shorts |
| `presshub_social_tiktok_shorts_max_words` | Short Script Length | integer | words | social / shorts | needs `presshub_social_tiktok_shorts_enabled` or `presshub_social_instagram_shorts_enabled` or `presshub_social_facebook_shorts_enabled` or `presshub_social_twitter_shorts_enabled` or `presshub_social_youtube_shorts_enabled` or `presshub_social_tiktok_slides_enabled` on |
| `presshub_social_tiktok_shorts_images` | Story Images per Short | integer | images | social / shorts | needs `presshub_social_tiktok_shorts_enabled` or `presshub_social_instagram_shorts_enabled` or `presshub_social_facebook_shorts_enabled` or `presshub_social_twitter_shorts_enabled` or `presshub_social_youtube_shorts_enabled` or `presshub_social_tiktok_slides_enabled` on |
| `presshub_social_tiktok_shorts_caption_words` | Short Post Text Length | integer | words | social / shorts | needs `presshub_social_tiktok_shorts_enabled` or `presshub_social_instagram_shorts_enabled` or `presshub_social_facebook_shorts_enabled` or `presshub_social_twitter_shorts_enabled` or `presshub_social_youtube_shorts_enabled` or `presshub_social_tiktok_slides_enabled` on |
| `presshub_social_tiktok_shorts_narrators` | Short Narrators | integer | narrators | social / shorts | needs `presshub_social_tiktok_shorts_enabled` or `presshub_social_instagram_shorts_enabled` or `presshub_social_facebook_shorts_enabled` or `presshub_social_twitter_shorts_enabled` or `presshub_social_youtube_shorts_enabled` on |
| `presshub_social_tiktok_shorts_voice_1` | Short Narrator Voice | string |  | social / shorts | needs `presshub_social_tiktok_shorts_enabled` or `presshub_social_instagram_shorts_enabled` or `presshub_social_facebook_shorts_enabled` or `presshub_social_twitter_shorts_enabled` or `presshub_social_youtube_shorts_enabled` on |
| `presshub_social_tiktok_shorts_voice_2` | Second Narrator Voice | string |  | social / shorts | needs `presshub_social_tiktok_shorts_enabled` or `presshub_social_instagram_shorts_enabled` or `presshub_social_facebook_shorts_enabled` or `presshub_social_twitter_shorts_enabled` or `presshub_social_youtube_shorts_enabled` on |
| `presshub_social_tiktok_shorts_voice_speed` | Short voice speed (%) | integer | % | social / shorts | needs `presshub_social_tiktok_shorts_enabled` or `presshub_social_instagram_shorts_enabled` or `presshub_social_facebook_shorts_enabled` or `presshub_social_twitter_shorts_enabled` or `presshub_social_youtube_shorts_enabled` on, was: Short Voice Speed |
| `presshub_social_tiktok_shorts_music_enabled` | Shorts Background Music | boolean |  | social / shorts | checkbox |
| `presshub_social_tiktok_shorts_music_volume` | Music volume (%) | integer | % | social / shorts | needs `presshub_social_tiktok_shorts_music_enabled` on, was: Music Volume |
| `presshub_social_tiktok_shorts_music_tracks` | Music Tracks per Mood | integer | tracks | social / shorts | needs `presshub_social_tiktok_shorts_music_enabled` on |
| `presshub_social_alert_email_enabled` | Enable Failure Email Alerts | boolean |  | social / queue | checkbox |
| `presshub_social_alert_email_address` | Alert Recipient Email | string |  | social / queue |  |
| `presshub_social_prompt_system` | System Prompt (All Platforms) | string |  | social / prompts |  |
| `presshub_social_prompt_post_images` | AI Post Images: Planning Prompt | string |  | social / prompts |  |
| `presshub_social_prompt_post_image_style` | AI Post Images: Image Prompt | string |  | social / prompts |  |
| `presshub_social_prompt_tiktok_shorts_image_style` | TikTok Shorts: Image Prompt | string |  | social / shorts |  |
| `presshub_social_prompt_tiktok_shorts_image_moods` | TikTok Shorts: Image Styles per Mood | string |  | social / shorts |  |
| `presshub_social_prompt_tiktok_shorts_tts_style` | TikTok Shorts: Narration Style | string |  | social / shorts |  |
| `presshub_social_prompt_tiktok_shorts_music` | TikTok Shorts: Music Prompts | string |  | social / shorts |  |
| `presshub_social_prompt_tiktok_slides_sounds` | TikTok Photo Slides: Sound Searches | string |  | social / shorts | needs `presshub_social_tiktok_slides_enabled` on |
| `presshub_social_prompt_tiktok_brief` | Daily Brief: Script Prompt | string |  | social / shorts |  |
| `presshub_social_prompt_light_story` | Daily Light Story: Prompt | string |  | social / shorts |  |
| `presshub_social_prompt_light_story_write` | Daily Light Story: Writing Prompt | string |  | social / shorts |  |
| `presshub_social_prompt_tiktok_article_short` | Article Shorts: Script Prompt | string |  | social / shorts |  |
| `presshub_social_prompt_tiktok_shorts` | TikTok Shorts: Script Prompt | string |  | social / shorts |  |
| `presshub_social_prompt_twitter` | X/Twitter Caption Prompt | string |  | social / prompts |  |
| `presshub_social_template_twitter` | X/Twitter Static Fallback Template | string |  | social / prompts |  |
| `presshub_social_prompt_facebook` | Facebook Caption Prompt | string |  | social / prompts |  |
| `presshub_social_template_facebook` | Facebook Static Fallback Template | string |  | social / prompts |  |
| `presshub_social_prompt_instagram` | Instagram Caption Prompt | string |  | social / prompts |  |
| `presshub_social_template_instagram` | Instagram Static Fallback Template | string |  | social / prompts |  |
| `presshub_social_prompt_tiktok` | TikTok Caption Prompt | string |  | social / prompts |  |
| `presshub_social_template_tiktok` | TikTok Static Fallback Template | string |  | social / prompts |  |
| `presshub_social_prompt_youtube` | YouTube Caption Prompt | string |  | social / prompts |  |
| `presshub_social_template_youtube` | YouTube Static Fallback Template | string |  | social / prompts |  |
| `presshub_social_strip_popular_enabled` | Show Popular social media strip | boolean |  | social / strips | checkbox |
| `presshub_social_strip_popular_title` | Popular social strip title | string |  | social / strips | needs `presshub_social_strip_popular_enabled` on |
| `presshub_social_strip_popular_platforms` | Popular social strip platforms | array |  | social / strips | needs `presshub_social_strip_popular_enabled` on |
| `presshub_social_strip_popular_placement` | Popular social strip placement | string |  | social / strips | needs `presshub_social_strip_popular_enabled` on |
| `presshub_social_strip_popular_orientation` | Popular social strip orientation | string |  | social / strips | needs `presshub_social_strip_popular_enabled` on |
| `presshub_social_strip_popular_count` | Popular social strip post count | integer | posts | social / strips | needs `presshub_social_strip_popular_enabled` on |
| `presshub_social_strip_trending_enabled` | Show Trending social media strip | boolean |  | social / strips | checkbox |
| `presshub_social_strip_trending_title` | Trending social strip title | string |  | social / strips | needs `presshub_social_strip_trending_enabled` on |
| `presshub_social_strip_trending_platforms` | Trending social strip platforms | array |  | social / strips | needs `presshub_social_strip_trending_enabled` on |
| `presshub_social_strip_trending_placement` | Trending social strip placement | string |  | social / strips | needs `presshub_social_strip_trending_enabled` on |
| `presshub_social_strip_trending_orientation` | Trending social strip orientation | string |  | social / strips | needs `presshub_social_strip_trending_enabled` on |
| `presshub_social_strip_trending_count` | Trending social strip post count | integer | posts | social / strips | needs `presshub_social_strip_trending_enabled` on |

## Social listening (`social-listening`, 32)

| Option | Label | Type | Unit | Stored as | Notes |
|---|---|---|---|---|---|
| `presshub_ai_social_monitor_enabled` | Monitor Social Accounts | string |  | ai / social_listening | checkbox |
| `presshub_ai_social_monitor_interval_min` | Social scan interval (min) | integer | min | ai / social_listening | needs `presshub_ai_social_monitor_enabled` on, was: Scan Schedule |
| `presshub_ai_social_monitor_max_age_hours` | Oldest social post read (h) | integer | h | ai / social_listening | needs `presshub_ai_social_monitor_enabled` on, was: Scan Schedule |
| `presshub_ai_social_monitor_max_posts_per_account` | Social posts per account | integer | posts | ai / social_listening | needs `presshub_ai_social_monitor_enabled` on, was: Post Limits |
| `presshub_ai_social_monitor_max_posts_per_harvest` | Social posts per harvest | integer | posts | ai / social_listening | needs `presshub_ai_social_monitor_enabled` on, was: Post Limits |
| `presshub_ai_social_monitor_x_list_url` | X List (optional) | string |  | ai / social_listening | needs `presshub_ai_social_monitor_enabled` on |
| `presshub_ai_social_monitor_transcribe_videos` | Transcribe social videos | string |  | ai / social_listening | checkbox, needs `presshub_ai_social_monitor_enabled` on, was: Videos |
| `presshub_ai_social_monitor_max_video_seconds` | Longest video transcribed (s) | integer | s | ai / social_listening | needs `presshub_ai_social_monitor_enabled` on, was: Videos |
| `presshub_ai_social_monitor_max_video_mb` | Largest video transcribed (MB) | integer | MB | ai / social_listening | needs `presshub_ai_social_monitor_enabled` on, was: Videos |
| `presshub_ai_social_trending_enabled` | Publish trending roundup | string |  | ai / social_listening | checkbox, was: Publish Trending Roundup |
| `presshub_ai_social_trending_image_source` | Roundup featured image | string |  | ai / social_listening | needs `presshub_ai_social_trending_enabled` on |
| `presshub_ai_social_trending_times` | Daily roundup times | string |  | ai / social_listening | needs `presshub_ai_social_trending_enabled` on |
| `presshub_ai_social_trending_platform_x` | Trending from X | string |  | ai / social_listening | checkbox, needs `presshub_ai_social_trending_enabled` on, was: Platforms |
| `presshub_ai_social_trending_platform_tiktok` | Trending from TikTok | string |  | ai / social_listening | checkbox, needs `presshub_ai_social_trending_enabled` on, was: Platforms |
| `presshub_ai_social_trending_platform_instagram` | Trending from Instagram | string |  | ai / social_listening | checkbox, needs `presshub_ai_social_trending_enabled` on, was: Platforms |
| `presshub_ai_social_trending_platform_facebook` | Trending from Facebook | string |  | ai / social_listening | checkbox, needs `presshub_ai_social_trending_enabled` on, was: Platforms |
| `presshub_ai_social_trending_keywords` | Search Terms (X, TikTok) | string |  | ai / social_listening | needs `presshub_ai_social_trending_enabled` on |
| `presshub_ai_social_trending_hashtags` | Hashtags (Instagram, TikTok) | string |  | ai / social_listening | needs `presshub_ai_social_trending_enabled` on |
| `presshub_ai_social_trending_facebook_pages` | Facebook Pages | string |  | ai / social_listening | needs `presshub_ai_social_trending_enabled` on |
| `presshub_ai_social_trending_category` | Trending roundup category | string |  | ai / social_listening | needs `presshub_ai_social_trending_enabled` on, was: Roundup Post |
| `presshub_ai_social_trending_post_mode` | Trending roundup post mode | string |  | ai / social_listening | needs `presshub_ai_social_trending_enabled` on, was: Roundup Post |
| `presshub_ai_social_trending_post_status` | Trending roundup post status | string |  | ai / social_listening | needs `presshub_ai_social_trending_enabled` on, was: Roundup Post |
| `presshub_ai_social_trending_title` | Trending roundup title | string |  | ai / social_listening | needs `presshub_ai_social_trending_enabled` on, was: Roundup Post |
| `presshub_ai_social_trending_max_items` | Posts in the roundup | integer | posts | ai / social_listening | needs `presshub_ai_social_trending_enabled` on, was: Selection |
| `presshub_ai_social_trending_max_per_platform` | Trending posts per platform | integer | posts | ai / social_listening | needs `presshub_ai_social_trending_enabled` on, was: Selection |
| `presshub_ai_social_trending_max_age_hours` | Oldest trending post (h) | integer | h | ai / social_listening | needs `presshub_ai_social_trending_enabled` on, was: Selection |
| `presshub_ai_social_trending_min_engagement` | Minimum trending engagement | integer | engagement points | ai / social_listening | needs `presshub_ai_social_trending_enabled` on, was: Selection |
| `presshub_ai_social_trending_excluded_words` | Excluded Words | string |  | ai / social_listening | needs `presshub_ai_social_trending_enabled` on |
| `presshub_ai_social_trending_summary_enabled` | AI summary at the top of the roundup | string |  | ai / social_listening | checkbox, needs `presshub_ai_social_trending_enabled` on, was: AI summary |
| `presshub_ai_social_trending_briefing_enabled` | Use trending posts in the briefing | string |  | ai / social_listening | checkbox, needs `presshub_ai_social_trending_enabled` on, was: Use in the Briefing |
| `presshub_ai_social_trending_briefing_count` | Trending posts given to the briefing | integer | posts | ai / social_listening | needs `presshub_ai_social_trending_enabled` on, was: Use in the Briefing |
| `presshub_ai_social_trending_max_per_account` | Trending posts per account | integer | posts | ai / social_listening | needs `presshub_ai_social_trending_enabled` on |

## Site & system (`site-system`, 20)

| Option | Label | Type | Unit | Stored as | Notes |
|---|---|---|---|---|---|
| `presshub_ai_debug_prompts` | Raw debug dump: prompts | boolean |  | ai / advanced | checkbox, was: Raw debug dump (developer use) |
| `presshub_ai_rate_limit_enabled` | Enable Per-User Rate Limit | boolean |  | ai / advanced | checkbox |
| `presshub_ai_rate_limit_per_hour` | Requests per window | integer | requests | ai / advanced | was: Requests per Window |
| `presshub_ai_rate_limit_window_seconds` | Rate limit window (s) | integer | s | ai / advanced | was: Window Length (seconds) |
| `presshub_ai_research_retention_days` | Research Log Retention (days) | integer | days | ai / advanced |  |
| `presshub_ai_research_orchestrator_result_retention_days` | Orchestrator tool results | integer | days | ai / advanced |  |
| `presshub_ai_log_level` | Diagnostic Log Level | string |  | ai / advanced |  |
| `presshub_ai_log_tts_payloads` | Raw debug dump: TTS payloads | boolean |  | ai / advanced | checkbox, was: Raw debug dump (developer use) |
| `presshub_ai_generation_record_retention_days` | Generation Record Retention (days) | integer | days | ai / advanced |  |
| `presshub_ai_log_file_retention_days` | Log File Retention (days) | integer | days | ai / advanced |  |
| `presshub_ai_token_log_retention_days` | Token Log Retention (days) | integer | days | ai / advanced |  |
| `presshub_ai_audit_log_retention_days` | Audit Log Retention (days) | integer | days | ai / advanced |  |
| `presshub_ai_log_export_max_span_days` | Log Export Maximum Time Span (days) | integer | days | ai / advanced |  |
| `presshub_ai_log_export_max_size_mb` | Log Export Maximum Size (MB) | integer | MB | ai / advanced |  |
| `presshub_ai_log_export_collapse_repeats` | Collapse identical repeated export rows | boolean |  | ai / advanced | checkbox |
| `presshub_ai_export_pull_rate_limit_per_hour` | Export pull rate limit | integer | requests/hour | ai / advanced |  |
| `presshub_ai_backup_keep` | Backups to keep | integer | backups | ai / advanced |  |
| `presshub_ai_social_meta_enabled` | Enable Social Metadata (OpenGraph & Twitter Cards) | boolean |  | ai / advanced | checkbox |
| `presshub_ai_social_meta_all_posts` | Enable for All Published Posts | boolean |  | ai / advanced | checkbox |
| `presshub_ai_memory_retention_days` | Memory Retention Window (days) | integer | days | ai / knowledge | needs `presshub_ai_memory_enabled` on |

## Developer filters

Hooks for developers and hosting. Where a filter has a related setting, the filter adjusts the saved value; the rest stay code-only.

| Filter | Related setting |
|---|---|
| `presshub_ai_approval_imap_client` | code only |
| `presshub_ai_approval_mailbox_client` | code only |
| `presshub_ai_briefing_cap` | code only |
| `presshub_ai_briefing_claim_check` | `presshub_ai_claim_check_enabled` |
| `presshub_ai_briefing_curation_grace_sec` | code only |
| `presshub_ai_briefing_split_steps` | code only |
| `presshub_ai_briefing_step_lost_after_sec` | code only |
| `presshub_ai_briefing_step_max_continuations` | code only |
| `presshub_ai_briefing_step_max_requeues` | code only |
| `presshub_ai_briefing_step_time_budget_sec` | code only |
| `presshub_ai_briefing_title_max_chars` | code only |
| `presshub_ai_chat_system_prompt` | code only |
| `presshub_ai_classify_intent_prompt` | code only |
| `presshub_ai_client_ip_header` | code only |
| `presshub_ai_composed_chat_system_prompt` | code only |
| `presshub_ai_composed_curator_system_prompt` | code only |
| `presshub_ai_composed_podcast_system_prompt` | code only |
| `presshub_ai_composed_research_system_prompt` | code only |
| `presshub_ai_composed_system_prompt` | code only |
| `presshub_ai_corrections_budgets` | code only |
| `presshub_ai_cost_prices` | code only |
| `presshub_ai_crawl_delay_ms` | code only |
| `presshub_ai_curator_system_prompt` | code only |
| `presshub_ai_debug_prompts` | `presshub_ai_debug_prompts` |
| `presshub_ai_draft_system_prompt` | code only |
| `presshub_ai_draft_user_prompt` | code only |
| `presshub_ai_editorial_agenda_budgets` | `presshub_ai_editorial_agenda_budgets` |
| `presshub_ai_enable_llm_extractor` | code only |
| `presshub_ai_enable_social_meta` | code only |
| `presshub_ai_fact_check_hosts` | code only |
| `presshub_ai_fact_checks_budgets` | code only |
| `presshub_ai_fact_checks_enabled` | code only |
| `presshub_ai_fetch_source_urls` | `presshub_ai_fetch_urls` |
| `presshub_ai_gate_release_lock_margin_sec` | code only |
| `presshub_ai_gate_release_sweep_delay_sec` | code only |
| `presshub_ai_harvest_max_links_per_source` | code only |
| `presshub_ai_harvest_min_rss_words` | code only |
| `presshub_ai_harvest_min_title_words` | code only |
| `presshub_ai_harvest_min_word_count` | code only |
| `presshub_ai_harvest_time_budget` | `presshub_ai_harvest_time_budget` |
| `presshub_ai_memory_editor_url` | code only |
| `presshub_ai_model_context_window_tokens` | code only |
| `presshub_ai_podcast_host1_name` | code only |
| `presshub_ai_podcast_host2_name` | code only |
| `presshub_ai_podcast_host3_name` | code only |
| `presshub_ai_podcast_lead_enabled` | `presshub_ai_podcast_lead_enabled` |
| `presshub_ai_podcast_lead_text` | code only |
| `presshub_ai_podcast_producer_system_prompt` | code only |
| `presshub_ai_podcast_show_notes_enabled` | `presshub_ai_podcast_show_notes_enabled` |
| `presshub_ai_podcast_words_per_minute` | code only |
| `presshub_ai_policy_fiches_budgets` | `presshub_ai_policy_fiches_budgets` |
| `presshub_ai_policy_fiches_enabled` | `presshub_ai_policy_fiches_enabled` |
| `presshub_ai_pool_cleanup_enabled` | `presshub_ai_pool_cleanup_enabled` |
| `presshub_ai_pool_drop_told` | code only |
| `presshub_ai_pool_duplicate_similarity` | `presshub_ai_pool_duplicate_similarity` |
| `presshub_ai_pool_max_age_hours` | `presshub_ai_pool_max_age_hours` |
| `presshub_ai_pool_min_scraped_words` | code only |
| `presshub_ai_pool_promo_patterns` | code only |
| `presshub_ai_research_articles_evidence_pack` | code only |
| `presshub_ai_research_orchestrator_tools` | code only |
| `presshub_ai_research_system_prompt` | code only |
| `presshub_ai_research_watchdog_days` | code only |
| `presshub_ai_scorecard_system_prompt` | code only |
| `presshub_ai_scorecard_user_prompt` | code only |
| `presshub_ai_settings_cap` | code only |
| `presshub_ai_smtp_transport` | code only |
| `presshub_ai_social_meta_all_posts` | code only |
| `presshub_ai_stakeholders_budgets` | `presshub_ai_stakeholders_budgets` |
| `presshub_ai_stakeholders_enabled` | `presshub_ai_stakeholders_enabled` |
| `presshub_ai_url_fetcher_headers` | code only |
| `presshub_legacy_admin_redirects` | code only |
| `presshub_settings_registry` | code only |
| `presshub_social_briefing_text_video` | code only |
| `presshub_social_defer_enqueue` | code only |
| `presshub_social_post_gate_checks` | code only |
| `presshub_social_post_image_aspect` | code only |
| `presshub_social_settings_cap` | code only |
| `presshub_social_shorts_platform_stagger_minutes` | code only |
| `presshub_social_tiktok_shorts_cancel_superseded` | code only |
| `presshub_social_tiktok_story_post_format` | code only |
| `presshub_social_trending_max_per_account` | `presshub_ai_social_trending_max_per_account` |
| `presshub_social_trending_run_lead_sec` | code only |
| `presshub_social_trending_slot_late_sec` | code only |
| `presshub_social_twitter_max_video_seconds` | code only |

## Scheduled for removal

None.

## Removed in 2.45.0 and 2.46.0 and 2.71.0 and 2.95.0 and 2.116.0 and 2.143.0 (#237)

Deleted on the first admin request after the upgrade, after a copy of all settings (no secrets) was saved; the report is on PressHub → Usage & logs. Reading one fires `_doing_it_wrong()` for one release.

| Option | Removed in | Evidence it was unused |
|---|---|---|
| `presshub_social_github_token` | 2.45.0 | Plugin updates read `presshub_ai_github_token` only; `get_github_token()` in Social storage had no caller. On upgrade the value is copied into `presshub_ai_github_token` when that one is empty. |
| `presshub_social_twitter_api_key` | 2.45.0 | No code read the X OAuth1 consumer key, consumer secret or access secret; posting to X uses the bearer token, the access token or the worker. |
| `presshub_social_twitter_api_secret` | 2.45.0 | No code read the X OAuth1 consumer key, consumer secret or access secret; posting to X uses the bearer token, the access token or the worker. |
| `presshub_social_twitter_access_secret` | 2.45.0 | No code read the X OAuth1 consumer key, consumer secret or access secret; posting to X uses the bearer token, the access token or the worker. |
| `presshub_ai_briefing_podcast_prompt_1` | 2.45.0 | `resolve_podcast_prompt()` reads only the per-style options (`…_prompt_N_<style>`); the bare names were used as a prefix string, never read. Not shown on any section since #246. |
| `presshub_ai_briefing_podcast_prompt_2` | 2.45.0 | `resolve_podcast_prompt()` reads only the per-style options (`…_prompt_N_<style>`); the bare names were used as a prefix string, never read. Not shown on any section since #246. |
| `presshub_ai_briefing_podcast_prompt_3` | 2.45.0 | `resolve_podcast_prompt()` reads only the per-style options (`…_prompt_N_<style>`); the bare names were used as a prefix string, never read. Not shown on any section since #246. |
| `presshub_ai_api_key` | 2.46.0 | Superseded by the per-provider keys in Connections. Read only as a fallback when a provider record had no key; on presshub.cy it was the same key as the main Gemini provider. On upgrade it is copied into a provider of the `presshub_ai_provider` type when none of that type has a key; a different key is kept unread for one release. |
| `presshub_ai_remove_api_key` | 2.46.0 | The "Remove stored key" flag of the key above. |
| `presshub_ai_gemini_api_key` | 2.46.0 | Never registered or shown; read only as a fallback after the Gemini provider record. Same upgrade rule (copied into the Gemini provider when it has no key). |
| `presshub_ai_briefing_tts_api_key` | 2.46.0 | Speech resolves the provider chosen for Speech in AI models first (`resolve_gemini_api_key()`), then any Gemini provider; the separate key was a later fallback. On presshub.cy it was the same key as the "Google Gemini (3.8 Speech)" provider. Same upgrade rule. |
| `presshub_ai_remove_briefing_tts_api_key` | 2.46.0 | The "Remove stored key" flag of the key above. |
| `presshub_ai_provider` | 2.71.0 | Never shown since the Provider Store; read only as fallbacks when a provider record had no value or no provider was configured. Each provider in Connections has its own model and tuning, and AI models picks the provider per task. Read once more by `PressHub_AI_Provider_Store::migrate_legacy_options()` (run before the delete) for sites that never migrated. |
| `presshub_ai_model_openai` | 2.71.0 | Never shown since the Provider Store; read only as fallbacks when a provider record had no value or no provider was configured. Each provider in Connections has its own model and tuning, and AI models picks the provider per task. Read once more by `PressHub_AI_Provider_Store::migrate_legacy_options()` (run before the delete) for sites that never migrated. |
| `presshub_ai_temperature_openai` | 2.71.0 | Never shown since the Provider Store; read only as fallbacks when a provider record had no value or no provider was configured. Each provider in Connections has its own model and tuning, and AI models picks the provider per task. Read once more by `PressHub_AI_Provider_Store::migrate_legacy_options()` (run before the delete) for sites that never migrated. |
| `presshub_ai_max_tokens_openai` | 2.71.0 | Never shown since the Provider Store; read only as fallbacks when a provider record had no value or no provider was configured. Each provider in Connections has its own model and tuning, and AI models picks the provider per task. Read once more by `PressHub_AI_Provider_Store::migrate_legacy_options()` (run before the delete) for sites that never migrated. |
| `presshub_ai_timeout_openai` | 2.71.0 | Never shown since the Provider Store; read only as fallbacks when a provider record had no value or no provider was configured. Each provider in Connections has its own model and tuning, and AI models picks the provider per task. Read once more by `PressHub_AI_Provider_Store::migrate_legacy_options()` (run before the delete) for sites that never migrated. |
| `presshub_ai_model_anthropic` | 2.71.0 | Never shown since the Provider Store; read only as fallbacks when a provider record had no value or no provider was configured. Each provider in Connections has its own model and tuning, and AI models picks the provider per task. Read once more by `PressHub_AI_Provider_Store::migrate_legacy_options()` (run before the delete) for sites that never migrated. |
| `presshub_ai_temperature_anthropic` | 2.71.0 | Never shown since the Provider Store; read only as fallbacks when a provider record had no value or no provider was configured. Each provider in Connections has its own model and tuning, and AI models picks the provider per task. Read once more by `PressHub_AI_Provider_Store::migrate_legacy_options()` (run before the delete) for sites that never migrated. |
| `presshub_ai_max_tokens_anthropic` | 2.71.0 | Never shown since the Provider Store; read only as fallbacks when a provider record had no value or no provider was configured. Each provider in Connections has its own model and tuning, and AI models picks the provider per task. Read once more by `PressHub_AI_Provider_Store::migrate_legacy_options()` (run before the delete) for sites that never migrated. |
| `presshub_ai_timeout_anthropic` | 2.71.0 | Never shown since the Provider Store; read only as fallbacks when a provider record had no value or no provider was configured. Each provider in Connections has its own model and tuning, and AI models picks the provider per task. Read once more by `PressHub_AI_Provider_Store::migrate_legacy_options()` (run before the delete) for sites that never migrated. |
| `presshub_ai_model_gemini` | 2.71.0 | Never shown since the Provider Store; read only as fallbacks when a provider record had no value or no provider was configured. Each provider in Connections has its own model and tuning, and AI models picks the provider per task. Read once more by `PressHub_AI_Provider_Store::migrate_legacy_options()` (run before the delete) for sites that never migrated. |
| `presshub_ai_temperature_gemini` | 2.71.0 | Never shown since the Provider Store; read only as fallbacks when a provider record had no value or no provider was configured. Each provider in Connections has its own model and tuning, and AI models picks the provider per task. Read once more by `PressHub_AI_Provider_Store::migrate_legacy_options()` (run before the delete) for sites that never migrated. |
| `presshub_ai_max_tokens_gemini` | 2.71.0 | Never shown since the Provider Store; read only as fallbacks when a provider record had no value or no provider was configured. Each provider in Connections has its own model and tuning, and AI models picks the provider per task. Read once more by `PressHub_AI_Provider_Store::migrate_legacy_options()` (run before the delete) for sites that never migrated. |
| `presshub_ai_timeout_gemini` | 2.71.0 | Never shown since the Provider Store; read only as fallbacks when a provider record had no value or no provider was configured. Each provider in Connections has its own model and tuning, and AI models picks the provider per task. Read once more by `PressHub_AI_Provider_Store::migrate_legacy_options()` (run before the delete) for sites that never migrated. |
| `presshub_ai_openai_org` | 2.71.0 | Never shown; read as a fallback header when the provider record set none. On upgrade it is copied into the `OpenAI-Organization` / `anthropic-version` header of every provider of that type that sets none. |
| `presshub_ai_anthropic_version` | 2.71.0 | Never shown; read as a fallback header when the provider record set none. On upgrade it is copied into the `OpenAI-Organization` / `anthropic-version` header of every provider of that type that sets none. |
| `presshub_ai_briefing_morning_podcast_title_prefix` | 2.71.0 | Never shown; read only when `presshub_ai_briefing_podcast_title_prefix` was not set. On upgrade it is copied there in that case. |
| `presshub_ai_briefing_featured_image_ids` | 2.71.0 | Never shown; read only while the Morning pool was empty. On upgrade it is copied into an empty Morning pool. |
| `presshub_social_enabled_twitter` | 2.71.0 | Never shown; kept in step with `presshub_social_enabled_platforms`, which they could override. On upgrade they are folded into the list (on adds the platform, off removes it). |
| `presshub_social_enabled_facebook` | 2.71.0 | Never shown; kept in step with `presshub_social_enabled_platforms`, which they could override. On upgrade they are folded into the list (on adds the platform, off removes it). |
| `presshub_social_enabled_instagram` | 2.71.0 | Never shown; kept in step with `presshub_social_enabled_platforms`, which they could override. On upgrade they are folded into the list (on adds the platform, off removes it). |
| `presshub_social_enabled_tiktok` | 2.71.0 | Never shown; kept in step with `presshub_social_enabled_platforms`, which they could override. On upgrade they are folded into the list (on adds the platform, off removes it). |
| `presshub_social_enabled_youtube` | 2.71.0 | Never shown; kept in step with `presshub_social_enabled_platforms`, which they could override. On upgrade they are folded into the list (on adds the platform, off removes it). |
| `presshub_ai_google_cloud_api_key` | 2.95.0 |  |
| `presshub_ai_remove_google_cloud_api_key` | 2.95.0 | The "Remove stored key" flag of the key above. |
| `presshub_ai_gcloud_project_id` | 2.95.0 |  |
| `presshub_ai_imagen_region` | 2.95.0 |  |
| `presshub_ai_briefing_tts_engine` | 2.95.0 |  |
| `presshub_ai_social_trending_interval_hours` | 2.116.0 | Replaced by the daily go-live times (`presshub_ai_social_trending_times`) in #337. On upgrade the old interval, quiet hours and share-after hour are copied into the daily times when those are not set, then removed. |
| `presshub_ai_social_trending_share_after_hour` | 2.116.0 | Replaced by the daily go-live times (`presshub_ai_social_trending_times`) in #337. On upgrade the old interval, quiet hours and share-after hour are copied into the daily times when those are not set, then removed. |
| `presshub_ai_social_trending_quiet_from_hour` | 2.116.0 | Replaced by the daily go-live times (`presshub_ai_social_trending_times`) in #337. On upgrade the old interval, quiet hours and share-after hour are copied into the daily times when those are not set, then removed. |
| `presshub_ai_social_trending_quiet_until_hour` | 2.116.0 | Replaced by the daily go-live times (`presshub_ai_social_trending_times`) in #337. On upgrade the old interval, quiet hours and share-after hour are copied into the daily times when those are not set, then removed. |
| `presshub_ai_journalist_team_enabled` | 2.143.0 |  |
| `presshub_ai_journalist_team_fallback_enabled` | 2.143.0 |  |
| `presshub_ai_journalist_team_max_drafting_rounds` | 2.143.0 |  |
| `presshub_ai_journalist_team_max_calls` | 2.143.0 |  |
| `presshub_ai_journalist_team_max_active_minutes` | 2.143.0 |  |
| `presshub_ai_journalist_team_fact_checker_enabled` | 2.143.0 |  |
| `presshub_ai_journalist_team_copy_editor_enabled` | 2.143.0 |  |
| `presshub_ai_journalist_team_legal_reviewer_enabled` | 2.143.0 |  |
| `presshub_ai_journalist_team_seo_editor_enabled` | 2.143.0 |  |
| `presshub_ai_journalist_team_approval_editor` | 2.143.0 |  |
| `presshub_ai_journalist_team_max_comment_rounds` | 2.143.0 |  |
| `presshub_ai_research_articles_status` | 2.143.0 |  |
| `presshub_ai_research_writer_prompt` | 2.143.0 |  |
