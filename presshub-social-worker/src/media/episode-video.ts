/**
 * Podcast episode renderer: the whole Daily Briefing audio as a 16:9 video for YouTube
 * or a 9:16 one for TikTok, with the story images of the post's shorts and captions in
 * the same style as the shorts.
 *
 * - One scene per topic of the episode (WordPress matches each topic to the short about
 *   it). A scene cycles its images with a slow zoom or pan, a few seconds each.
 * - Captions that follow the voice a few words at a time, the spoken word highlighted in
 *   the speaker's colour (yellow for the first host, blue for the second), as in the
 *   shorts.
 * - The episode title for the first seconds, each later topic's title as it starts, and
 *   the current topic in a yellow label at the top left.
 * - The PressHub logo in the top-right corner, and the site's address at the end.
 *
 * The story images are 9:16. In the 16:9 video each is set, whole, on a blurred and
 * darkened copy of itself filling the frame, and a landscape image (the featured image)
 * fills the frame. In the 9:16 video it is the other way round: a story image fills the
 * frame and a landscape image is set whole on its blurred copy.
 *
 * Timings come from the timeline WordPress stores when it stitches the episode: measured
 * for WAV, estimated for MP3. Either way they are scaled to the real audio length here.
 * Without a timeline the video has no captions; without images it uses the branded
 * backgrounds.
 */
import path from 'path';
import fs from 'fs';
import crypto from 'crypto';
import sharp from 'sharp';
import { probeAudioDuration } from './video-generator';
import { WorkerLogger } from '../logger';
import { trimFlatBorders } from './image-borders';
import {
  ShortSegment,
  CaptionChunk,
  MotionSlot,
  COLORS,
  assTime,
  assEscape,
  timeWords,
  buildCaptionChunks,
  zoompanFor,
  audioGraph,
  resolveFfmpegPath,
  assertFfmpegCapabilities,
  logoPath,
  fontsDir,
  download,
  brandedBackgrounds,
  runFfmpeg,
} from './short-video';

export interface EpisodeScene {
  start: number;
  end: number;
  title?: string;
  images?: string[];
}

export interface GenerateEpisodeOptions {
  audioUrl?: string;
  audioPath?: string;
  /** Episode title, shown over the first seconds. */
  title: string;
  siteName?: string;
  /** Spoken turns, in seconds of the timeline. */
  segments?: ShortSegment[];
  /** One per topic, in seconds of the timeline. */
  scenes?: EpisodeScene[];
  /** Every story image, for an episode without scenes. */
  images?: string[];
  /** Local images, for tests. */
  imagePaths?: string[];
  /** Image used when there is no story image (the post's featured image). */
  fallbackImageUrl?: string;
  /** Length of the timeline, to fit it to the real audio. */
  timelineDuration?: number;
  /** Line shown at the end, e.g. "Ολόκληρη η ενημέρωση στο presshub.cy". */
  endCardLine?: string;
  /** 'landscape' (1920x1080, YouTube, the default) or 'portrait' (1080x1920, TikTok). */
  orientation?: EpisodeOrientation;
  fps?: number;
  outputDir?: string;
}

export interface EpisodeVideoResult {
  /** What the video lacks that the job asked for (no captions, story images that failed), for the job's report. */
  notes?: string[];
  filePath: string;
  width: number;
  height: number;
  duration: number;
  captions: number;
  images: number;
  scenes: number;
}

export type EpisodeOrientation = 'landscape' | 'portrait';

export const EPISODE_CANVAS = { width: 1920, height: 1080 };
export const EPISODE_PORTRAIT_CANVAS = { width: 1080, height: 1920 };

export function episodeCanvas(orientation?: EpisodeOrientation): { width: number; height: number } {
  return orientation === 'portrait' ? EPISODE_PORTRAIT_CANVAS : EPISODE_CANVAS;
}
/** Source images are prepared at 1.5x, so the slow zoom stays sharp. */
const SOURCE_SCALE = 1.5;
export const EPISODE_SLOT_SECONDS = 6;
/**
 * Most image shots in one video. Every shot is a chain in the FFmpeg filter graph, and
 * the whole command line must stay under Windows' 32,767 characters, so a long episode
 * holds each image a little longer instead.
 */
export const EPISODE_MAX_SLOTS = 120;
export const OPENING_SECONDS = 4.5;
export const TOPIC_CARD_SECONDS = 3.5;
export const EPISODE_END_SECONDS = 4;
/** A caption stays this long after its last word; the end line shows at least END_LINE_MIN_SECONDS. */
const CAPTION_HOLD_SECONDS = 0.4;
export const END_LINE_MIN_SECONDS = 2.5;
/** Most images in one episode; the same cap as WordPress (PressHub_Social_YouTube::EPISODE_MAX_IMAGES). */
export const EPISODE_MAX_IMAGES = 30;

interface EpisodeLayout {
  margin: number;
  labelY: number;
  captionY: number;
  cardY: number;
  logoWidth: number;
  logoY: number;
  captionSize: number;
  cardSize: number;
  labelSize: number;
  brandSize: number;
  endLineSize: number;
  /** Side margin of the captions and cards, in margins. */
  captionMargins: number;
}

const LANDSCAPE_LAYOUT: EpisodeLayout = {
  margin: 64,
  labelY: 56,
  captionY: 935,
  cardY: 470,
  logoWidth: 250,
  logoY: 44,
  captionSize: 70,
  cardSize: 84,
  labelSize: 34,
  brandSize: 36,
  endLineSize: 56,
  captionMargins: 3,
};

/**
 * The 9:16 layout follows the shorts: the label and logo below TikTok's top tabs, the
 * title cards a little above the middle and the captions below it, clear of TikTok's
 * caption, username and buttons at the bottom and on the right.
 */
const PORTRAIT_LAYOUT: EpisodeLayout = {
  margin: 90,
  labelY: 300,
  captionY: 1150,
  cardY: 860,
  logoWidth: 230,
  logoY: 262,
  captionSize: 84,
  cardSize: 96,
  labelSize: 40,
  brandSize: 38,
  endLineSize: 58,
  captionMargins: 1,
};

export function episodeLayout(orientation?: EpisodeOrientation): EpisodeLayout {
  return orientation === 'portrait' ? PORTRAIT_LAYOUT : LANDSCAPE_LAYOUT;
}

interface PreparedSlot extends MotionSlot {
  /** Index in the list of unique images. */
  image: number;
}

/**
 * Scales the timeline to the real audio length (the WAV timeline is exact, so the ratio
 * is about 1; an MP3 one is estimated) and drops turns and scenes that are not usable.
 * Scenes cover the whole audio: the first starts at 0 and the last ends at the end.
 */
export function fitTimeline(
  segments: ShortSegment[] | undefined,
  scenes: EpisodeScene[] | undefined,
  timelineDuration: number | undefined,
  audioDuration: number
): { segments: ShortSegment[]; scenes: EpisodeScene[] } {
  const lastEnd = Math.max(0, ...(segments || []).map((s) => Number(s?.end) || 0));
  const base = Number(timelineDuration) > 0 ? Number(timelineDuration) : lastEnd;
  const ratio = base > 0 && audioDuration > 0 ? audioDuration / base : 1;
  const clamp = (t: number) => Math.max(0, Math.min(audioDuration, t * ratio));

  const fitted = (segments || [])
    .filter((s) => s && typeof s.text === 'string' && s.text.trim() !== '' && Number.isFinite(Number(s.start)) && Number.isFinite(Number(s.end)) && Number(s.end) > Number(s.start))
    .map((s) => ({ speaker: Number(s.speaker) === 2 ? 2 : 1, text: s.text.trim(), start: clamp(Number(s.start)), end: clamp(Number(s.end)) }))
    .filter((s) => s.end > s.start)
    .sort((a, b) => a.start - b.start);

  const cleanScenes = (scenes || [])
    .filter((s) => s && Number.isFinite(Number(s.start)))
    .map((s) => ({ start: clamp(Number(s.start)), end: clamp(Number(s.end)), title: String(s.title || '').trim(), images: Array.isArray(s.images) ? s.images.filter((u) => typeof u === 'string' && u !== '') : [] }))
    .sort((a, b) => a.start - b.start);
  const out: EpisodeScene[] = [];
  cleanScenes.forEach((s, i) => {
    const start = i === 0 ? 0 : s.start;
    const end = i + 1 < cleanScenes.length ? cleanScenes[i + 1].start : audioDuration;
    if (end - start > 0.5 || out.length === 0) {
      out.push({ ...s, start, end: Math.max(end, start) });
    } else if (out.length > 0) {
      // A scene too short to show joins the one before it.
      out[out.length - 1].end = end;
    }
  });
  return { segments: fitted, scenes: out };
}

/**
 * Image shots of the video: each scene cycles its own images (by their index in the
 * list of unique images), about `slotSeconds` each, and the motion changes every shot.
 * Scenes without images use every image.
 */
export function planEpisodeSlots(scenes: EpisodeScene[], total: number, imageIndex: (url: string) => number, imageCount: number): PreparedSlot[] {
  const motions: MotionSlot['motion'][] = ['in', 'left', 'out', 'right'];
  const all = Array.from({ length: Math.max(1, imageCount) }, (_, i) => i);
  const list = (scenes.length > 0 ? scenes : [{ start: 0, end: total, images: [] as string[] }])
    .map((scene, si, arr) => ({ scene, duration: (si === arr.length - 1 ? total : Math.min(total, scene.end)) - scene.start }))
    .filter((x) => x.duration > 0)
    .slice(0, EPISODE_MAX_SLOTS);
  const slotSeconds = Math.max(EPISODE_SLOT_SECONDS, total / EPISODE_MAX_SLOTS);
  const counts = list.map((x) => Math.max(1, Math.round(x.duration / slotSeconds)));
  // A hard cap: rounding per scene must not push the total over EPISODE_MAX_SLOTS.
  while (counts.reduce((a, b) => a + b, 0) > EPISODE_MAX_SLOTS) {
    let widest = 0;
    counts.forEach((c, i) => {
      if (c > counts[widest]) widest = i;
    });
    if (counts[widest] <= 1) break;
    counts[widest]--;
  }
  const slots: PreparedSlot[] = [];
  list.forEach(({ scene, duration }, si) => {
    const own = (scene.images || []).map(imageIndex).filter((i) => i >= 0);
    const pool = own.length > 0 ? own : all;
    const count = counts[si];
    for (let k = 0; k < count; k++) {
      slots.push({ image: pool[k % pool.length], motion: motions[slots.length % motions.length], duration: duration / count });
    }
  });
  return slots;
}

export interface EpisodeAssOptions {
  title: string;
  siteName: string;
  chunks: CaptionChunk[];
  scenes: EpisodeScene[];
  totalDuration: number;
  hasLogo?: boolean;
  endCardLine?: string;
  orientation?: EpisodeOrientation;
}

/** ASS script of the episode: opening title, topic label and cards, captions, end line. */
export function buildEpisodeAssScript(opts: EpisodeAssOptions): string {
  const { width: W, height: H } = episodeCanvas(opts.orientation);
  const LAYOUT = episodeLayout(opts.orientation);
  const m = LAYOUT.margin;
  const cm = m * LAYOUT.captionMargins;
  const cx = W / 2;
  const total = opts.totalDuration;
  const lastSpeech = opts.chunks.length > 0 ? opts.chunks[opts.chunks.length - 1].end : 0;
  // After the last caption has gone (it stays 0.4 s past the voice).
  const endStart = Math.max(lastSpeech + CAPTION_HOLD_SECONDS, total - EPISODE_END_SECONDS);

  const header = [
    '[Script Info]',
    'ScriptType: v4.00+',
    `PlayResX: ${W}`,
    `PlayResY: ${H}`,
    'WrapStyle: 0',
    'ScaledBorderAndShadow: yes',
    'YCbCr Matrix: TV.709',
    '',
    '[V4+ Styles]',
    'Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding',
    `Style: Caption,Inter ExtraBold,${LAYOUT.captionSize},${COLORS.white},${COLORS.white},${COLORS.black},&H96000000,0,0,0,0,100,100,0,0,1,6,3,5,${cm},${cm},0,1`,
    `Style: Card,Inter Black,${LAYOUT.cardSize},${COLORS.white},${COLORS.white},${COLORS.black},&H96000000,0,0,0,0,100,100,0,0,1,7,4,5,${Math.max(m, cm - m)},${Math.max(m, cm - m)},0,1`,
    // Right margin clear of the logo in the top-right corner, so a long topic wraps before it.
    `Style: Label,Inter Black,${LAYOUT.labelSize},${COLORS.badgeText},${COLORS.badgeText},${COLORS.speaker1},&H00000000,0,0,0,0,100,100,1,0,3,12,0,7,${m},${m + LAYOUT.logoWidth + 48},0,1`,
    `Style: Brand,Inter ExtraBold,${LAYOUT.brandSize},${COLORS.white},${COLORS.white},${COLORS.black},&H96000000,0,0,0,0,100,100,0,0,1,3,2,9,${m},${m},0,1`,
    `Style: EndLine,Inter ExtraBold,${LAYOUT.endLineSize},${COLORS.speaker1},${COLORS.speaker1},${COLORS.black},&H96000000,0,0,0,0,100,100,0,0,1,5,2,5,${m},${m},0,1`,
    '',
    '[Events]',
    'Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text',
  ];

  const lines: string[] = [];
  const dialogue = (layer: number, start: number, end: number, style: string, text: string) => {
    const e = Math.min(end, total);
    if (e - start < 0.01) return;
    lines.push(`Dialogue: ${layer},${assTime(start)},${assTime(e)},${style},,0,0,0,,${text}`);
  };

  if (!opts.hasLogo) {
    dialogue(1, 0, total, 'Brand', `{\\pos(${W - m},${LAYOUT.labelY})}${assEscape(opts.siteName)}`);
  }

  // Opening: the episode title.
  const openingEnd = Math.min(OPENING_SECONDS, total / 3);
  if (opts.title.trim() !== '') {
    dialogue(
      2,
      0,
      openingEnd,
      'Card',
      `{\\pos(${cx},${LAYOUT.cardY})\\fscx85\\fscy85\\t(0,200,\\fscx100\\fscy100)\\fad(150,300)}${assEscape(opts.title)}`
    );
  }

  // The current topic at the top left; each later topic's title as it starts.
  opts.scenes.forEach((scene, i) => {
    const title = String(scene.title || '').trim();
    if (title === '') return;
    dialogue(1, Math.max(scene.start, i === 0 ? openingEnd : scene.start), Math.min(scene.end, endStart), 'Label', `{\\pos(${m},${LAYOUT.labelY})\\fad(250,150)}${assEscape(title)}`);
    if (i > 0) {
      dialogue(
        2,
        scene.start,
        Math.min(scene.start + TOPIC_CARD_SECONDS, scene.end),
        'Card',
        `{\\pos(${cx},${LAYOUT.cardY})\\fscx90\\fscy90\\t(0,180,\\fscx100\\fscy100)\\fad(150,300)}${assEscape(title)}`
      );
    }
  });

  // Captions, one event per word with the spoken word highlighted (as in the shorts).
  opts.chunks.forEach((chunk, ci) => {
    const next = opts.chunks[ci + 1];
    const chunkEnd = Math.min(next ? next.start : chunk.end + 0.4, chunk.end + 0.4);
    const highlight = chunk.speaker === 2 ? COLORS.speaker2 : COLORS.speaker1;
    chunk.words.forEach((word, wi) => {
      const start = wi === 0 ? chunk.start : word.start;
      const end = wi === chunk.words.length - 1 ? chunkEnd : chunk.words[wi + 1].start;
      if (end <= start) return;
      const pop = wi === 0 ? '\\fscx92\\fscy92\\t(0,90,\\fscx100\\fscy100)' : '';
      const text = chunk.words
        .map((w, k) => (k === wi ? `{\\c${highlight}&}${assEscape(w.text)}{\\c${COLORS.white}&}` : assEscape(w.text)))
        .join(' ');
      dialogue(3, start, end, 'Caption', `{\\pos(${cx},${LAYOUT.captionY})${pop}}${text}`);
    });
  });

  if (opts.endCardLine && opts.endCardLine.trim() !== '' && endStart < total) {
    dialogue(4, endStart, total, 'EndLine', `{\\pos(${cx},${LAYOUT.captionY})\\fad(300,0)}${assEscape(opts.endCardLine)}`);
  }

  return [...header, ...lines, ''].join('\n');
}

/**
 * Whether an image of this width/height ratio is cropped to fill the frame (it has about
 * the frame's shape) rather than set whole on a blurred copy of itself.
 */
export function fillsEpisodeFrame(ratio: number, orientation?: EpisodeOrientation): boolean {
  return orientation === 'portrait' ? ratio <= 0.75 : ratio >= 1.4;
}

/**
 * A story image as a frame at 1.5x: an image of about the frame's shape cropped to fill
 * it; any other whole, on a blurred and darkened copy of itself.
 */
async function prepareEpisodeImage(src: string, dest: string, orientation?: EpisodeOrientation): Promise<boolean> {
  const canvas = episodeCanvas(orientation);
  const w = Math.round(canvas.width * SOURCE_SCALE);
  const h = Math.round(canvas.height * SOURCE_SCALE);
  try {
    // Turned upright first, by the camera's EXIF orientation, and without flat
    // borders baked into a letterboxed AI picture.
    const upright = (await trimFlatBorders(src)).buffer;
    const meta = await sharp(upright).metadata();
    const ratio = (meta.width || 1) / (meta.height || 1);
    if (fillsEpisodeFrame(ratio, orientation)) {
      await sharp(upright).resize(w, h, { fit: 'cover', position: sharp.strategy.attention }).modulate({ saturation: 1.08 }).jpeg({ quality: 88 }).toFile(dest);
      return true;
    }
    const backdrop = await sharp(upright).resize(Math.round(w / 4), Math.round(h / 4), { fit: 'cover' }).blur(12).modulate({ brightness: 0.55, saturation: 1.1 }).toBuffer();
    const fg = await sharp(upright).resize({ height: Math.round(h * 0.94), width: Math.round(w * (orientation === 'portrait' ? 0.94 : 0.9)), fit: 'inside' }).modulate({ saturation: 1.08 }).toBuffer();
    const fgMeta = await sharp(fg).metadata();
    await sharp(backdrop)
      .resize(w, h)
      .composite([{ input: fg, left: Math.round((w - (fgMeta.width || 0)) / 2), top: Math.round((h - (fgMeta.height || 0)) / 2) }])
      .jpeg({ quality: 88 })
      .toFile(dest);
    return true;
  } catch (err: any) {
    WorkerLogger.warn('EpisodeVideo', `Could not use image ${src}: ${err.message}`);
    return false;
  }
}

/** Darkens the top (topic label) and the part with the captions. */
async function episodeShade(dir: string, orientation?: EpisodeOrientation): Promise<string> {
  const { width, height } = episodeCanvas(orientation);
  // In 9:16 the label sits lower and the captions just under the middle.
  const [top, clearFrom, clearTo] = orientation === 'portrait' ? ['0.5', '0.24', '0.5'] : ['0.45', '0.16', '0.62'];
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}">
  <defs><linearGradient id="s" x1="0" y1="0" x2="0" y2="1">
    <stop offset="0" stop-color="#000" stop-opacity="${top}"/>
    <stop offset="${clearFrom}" stop-color="#000" stop-opacity="0"/>
    <stop offset="${clearTo}" stop-color="#000" stop-opacity="0"/>
    <stop offset="1" stop-color="#000" stop-opacity="0.72"/>
  </linearGradient></defs>
  <rect width="100%" height="100%" fill="url(#s)"/>
</svg>`;
  const file = path.join(dir, 'shade.png');
  await sharp(Buffer.from(svg)).png().toFile(file);
  return file;
}

/** FFmpeg arguments of the episode. Paths are relative to the work directory. */
export function buildEpisodeFfmpegArgs(p: {
  slots: PreparedSlot[];
  images: string[];
  audio: string;
  shade: string;
  ass: string;
  fonts: string;
  output: string;
  fps: number;
  total: number;
  logo?: string;
  orientation?: EpisodeOrientation;
}): string[] {
  const { width, height } = episodeCanvas(p.orientation);
  const LAYOUT = episodeLayout(p.orientation);
  const used = Array.from(new Set(p.slots.map((s) => s.image))).sort((a, b) => a - b);
  const inputOf = new Map<number, number>();
  const args: string[] = ['-hide_banner', '-y'];
  used.forEach((img, i) => {
    inputOf.set(img, i);
    args.push('-i', p.images[img]);
  });
  const audioIdx = used.length;
  const shadeIdx = audioIdx + 1;
  args.push('-i', p.audio);
  args.push('-loop', '1', '-i', p.shade);
  const logoIdx = shadeIdx + 1;
  if (p.logo) {
    args.push('-loop', '1', '-framerate', String(p.fps), '-i', p.logo);
  }

  const parts: string[] = [];
  // Each image is read once and split into as many copies as it has shots.
  const uses = new Map<number, number>();
  p.slots.forEach((s) => uses.set(s.image, (uses.get(s.image) || 0) + 1));
  used.forEach((img) => {
    const n = uses.get(img) || 1;
    const outs = Array.from({ length: n }, (_, k) => `[i${img}_${k}]`).join('');
    parts.push(`[${inputOf.get(img)}:v]${n > 1 ? `split=${n}` : 'null'}${outs}`);
  });
  const taken = new Map<number, number>();
  // Frames from the running time, so rounding never builds up and every scene cut stays
  // where its topic starts (the last shot ends exactly at the end).
  const totalFrames = Math.round(p.total * p.fps);
  let elapsed = 0;
  let framesSoFar = 0;
  p.slots.forEach((slot, i) => {
    const k = taken.get(slot.image) || 0;
    taken.set(slot.image, k + 1);
    elapsed += slot.duration;
    const upTo = i === p.slots.length - 1 ? totalFrames : Math.min(totalFrames, Math.round(elapsed * p.fps));
    const frames = Math.max(1, upTo - framesSoFar);
    framesSoFar += frames;
    parts.push(`[i${slot.image}_${k}]${zoompanFor(slot.motion, frames, width, height, p.fps)},setsar=1,format=yuv420p[s${i}]`);
  });
  parts.push(`${p.slots.map((_, i) => `[s${i}]`).join('')}concat=n=${p.slots.length}:v=1:a=0[bg]`);
  parts.push(`[bg][${shadeIdx}:v]overlay=0:0:shortest=1[shaded]`);
  if (p.logo) {
    parts.push(`[${logoIdx}:v]format=rgba,scale=${LAYOUT.logoWidth}:-1[lg]`);
    parts.push(`[shaded][lg]overlay=x=W-w-${LAYOUT.margin}:y=${LAYOUT.logoY}:shortest=1[branded]`);
  } else {
    parts.push('[shaded]null[branded]');
  }
  parts.push(`[branded]subtitles=${p.ass}:fontsdir=${p.fonts},format=yuv420p[v]`);
  parts.push(...audioGraph(audioIdx, null, p.total));

  args.push(
    '-filter_complex', parts.join(';'),
    '-map', '[v]', '-map', '[a]',
    '-t', p.total.toFixed(3),
    '-r', String(p.fps),
    '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '21', '-pix_fmt', 'yuv420p',
    '-c:a', 'aac', '-b:a', '160k', '-ar', '44100',
    '-movflags', '+faststart',
    p.output
  );
  return args;
}

/** Renders a podcast episode. Throws on a missing voice track or an FFmpeg failure. */
export async function generateEpisodeVideo(options: GenerateEpisodeOptions): Promise<EpisodeVideoResult> {
  const orientation: EpisodeOrientation = options.orientation === 'portrait' ? 'portrait' : 'landscape';
  const { width, height } = episodeCanvas(orientation);
  const fps = options.fps && options.fps > 0 ? Math.round(options.fps) : 25;
  const outputDir = options.outputDir || path.resolve(process.cwd(), 'output');
  const ffmpegBin = resolveFfmpegPath();
  await assertFfmpegCapabilities(ffmpegBin);

  const work = path.join(outputDir, `episode-${Date.now()}-${crypto.randomBytes(3).toString('hex')}`);
  fs.mkdirSync(path.join(work, 'fonts'), { recursive: true });
  try {
    for (const f of fs.readdirSync(fontsDir())) {
      if (/\.(otf|ttf)$/i.test(f)) fs.copyFileSync(path.join(fontsDir(), f), path.join(work, 'fonts', f));
    }

    let audio = '';
    if (options.audioPath && fs.existsSync(options.audioPath)) {
      audio = path.join(work, `voice${path.extname(options.audioPath) || '.wav'}`);
      fs.copyFileSync(options.audioPath, audio);
    }
    if (!audio && options.audioUrl) {
      const ext = (options.audioUrl.match(/\.(wav|mp3|m4a|aac|ogg)(\?|$)/i)?.[1] || 'mp3').toLowerCase();
      const dest = path.join(work, `voice.${ext}`);
      if (await download(options.audioUrl, dest)) audio = dest;
    }
    if (!audio) {
      throw new Error('The podcast episode has no audio track to render.');
    }
    const audioDuration = await probeAudioDuration(audio);
    if (!audioDuration || audioDuration <= 0) {
      throw new Error(`Could not read the length of the episode's audio (${audio}).`);
    }
    const { segments, scenes } = fitTimeline(options.segments, options.scenes, options.timelineDuration, audioDuration);
    const chunks = buildCaptionChunks(timeWords(segments));
    // Silence is added after the audio so the end line is on screen for a moment after
    // the last caption.
    const lastSpeech = chunks.length > 0 ? chunks[chunks.length - 1].end : 0;
    const tail = options.endCardLine ? lastSpeech + CAPTION_HOLD_SECONDS + END_LINE_MIN_SECONDS : 0;
    const total = Math.round(Math.max(audioDuration + 0.5, tail) * 1000) / 1000;

    // Unique images: every scene's, then the flat list, then the featured image.
    const urls: string[] = [];
    const addUrl = (u: unknown) => {
      if (typeof u === 'string' && u !== '' && !urls.includes(u) && urls.length < EPISODE_MAX_IMAGES) urls.push(u);
    };
    scenes.forEach((s) => (s.images || []).forEach(addUrl));
    (options.images || []).forEach(addUrl);
    const storyUrls = urls.length;
    if (storyUrls === 0 && !(options.imagePaths || []).length) addUrl(options.fallbackImageUrl);

    const images: string[] = [];
    const indexOfUrl = new Map<string, number>();
    for (const [i, url] of urls.entries()) {
      const src = path.join(work, `src-${i}`);
      const dest = path.join(work, `img-${i}.jpg`);
      if ((await download(url, src)) && (await prepareEpisodeImage(src, dest, orientation))) {
        indexOfUrl.set(url, images.length);
        images.push(dest);
      }
    }
    for (const [i, src] of (options.imagePaths || []).entries()) {
      const dest = path.join(work, `local-${i}.jpg`);
      if (await prepareEpisodeImage(src, dest, orientation)) images.push(dest);
    }
    if (storyUrls > 0 && indexOfUrl.size === 0 && (options.imagePaths || []).length === 0) {
      // The job asked for story images and none could be used: fail (the job is retried)
      // rather than publish the episode on generic backgrounds.
      throw new Error(`None of the episode's ${storyUrls} story image(s) could be downloaded or read.`);
    }
    const usable = images.length;
    const notes: string[] = [];
    if (storyUrls > 0 && indexOfUrl.size < storyUrls) {
      notes.push(`${storyUrls - indexOfUrl.size} of ${storyUrls} story image(s) could not be used`);
    }
    if (usable === 0) {
      WorkerLogger.warn('EpisodeVideo', 'The episode has no usable image; rendering it on the branded background.');
      images.push(...(await brandedBackgrounds(work, Math.round((width * SOURCE_SCALE) / 2), Math.round((height * SOURCE_SCALE) / 2))));
    }

    const logoSrc = logoPath();
    let logo = '';
    if (logoSrc) {
      logo = path.join(work, 'logo.png');
      fs.copyFileSync(logoSrc, logo);
    }

    if (segments.length === 0) {
      WorkerLogger.warn('EpisodeVideo', 'The episode has no caption timeline; rendering it without captions.');
      notes.push('no captions (no caption timeline)');
    }
    for (const n of notes) WorkerLogger.warn('EpisodeVideo', `Episode rendered with ${n}.`);
    const ass = buildEpisodeAssScript({
      title: options.title || '',
      siteName: options.siteName || 'PressHub.Cy',
      chunks,
      scenes,
      totalDuration: total,
      hasLogo: Boolean(logo),
      endCardLine: options.endCardLine,
      orientation,
    });
    fs.writeFileSync(path.join(work, 'captions.ass'), ass, 'utf8');
    const shade = await episodeShade(work, orientation);

    const slots = planEpisodeSlots(scenes, total, (u) => indexOfUrl.get(u) ?? -1, images.length);
    const outName = `episode-${Date.now()}-${crypto.randomBytes(4).toString('hex')}.mp4`;
    const args = buildEpisodeFfmpegArgs({
      slots,
      images: images.map((f) => path.basename(f)),
      audio: path.basename(audio),
      shade: path.basename(shade),
      ass: 'captions.ass',
      fonts: 'fonts',
      output: outName,
      fps,
      total,
      logo: logo ? path.basename(logo) : undefined,
      orientation,
    });

    WorkerLogger.info('EpisodeVideo', `Rendering ${width}x${height} episode (${(total / 60).toFixed(1)} min, ${scenes.length} scene(s), ${usable} image(s), ${chunks.length} caption chunks, ${slots.length} shots)`);
    const started = Date.now();
    // A render that hangs is stopped: three times the episode's length, at least 20 minutes.
    await runFfmpeg(ffmpegBin, args, work, Math.max(20 * 60, total * 3) * 1000);
    const finalPath = path.join(outputDir, outName);
    fs.renameSync(path.join(work, outName), finalPath);
    WorkerLogger.info('EpisodeVideo', `Episode rendered in ${((Date.now() - started) / 1000).toFixed(1)}s: ${finalPath}`);

    return { filePath: finalPath, width, height, duration: total, captions: chunks.length, images: usable, scenes: scenes.length, ...(notes.length ? { notes } : {}) };
  } finally {
    fs.rmSync(work, { recursive: true, force: true });
  }
}
