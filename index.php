<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/Db.php';
require_once __DIR__ . '/lib/version.php';
require_once __DIR__ . '/lib/Deblur.php';   // Deblur::ENLARGE_MAX_SIDE for the photo view's Enlarge button
require_once __DIR__ . '/lib/Video.php';    // Video::FFMPEG for Settings' download size
require_once __DIR__ . '/lib/Updater.php';  // Updater::isInstalled
Db::get();
$settings = pf_load_settings();
$apiKeySet = $settings['api_key'] !== '';
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Photo Finder</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<style>
  :root { --bg:#0f1115; --panel:#181c24; --panel2:#21262f; --line:#2a3140; --text:#e6e8ee; --mute:#9aa3b2; --accent:#5b8def; --accent2:#7a5af8; --ok:#4ade80; --warn:#f59e0b; --err:#ef4444;
    /* WCAG AA: --err-text is red for text on the dark panels (5.5:1 on #21262f); --err-bg is red
       behind white text (5.6:1); --primary-bg is the primary button (white text 4.7:1, hover 5.9:1). */
    --err-text:#f87171; --err-bg:#c62828; --primary-bg:#3a6fd8; --primary-bg-hover:#2f5fc4; }
  * { box-sizing: border-box; }
  body { margin: 0; font: 14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif; background: var(--bg); color: var(--text); }
  header { background: var(--panel); border-bottom: 1px solid var(--line); padding: 12px 18px; display:flex; gap:12px; align-items:center; flex-wrap:wrap; position:sticky; top:0; z-index:10; }
  header h1 { font-size: 18px; margin: 0 12px 0 0; font-weight: 600; }
  .search { flex: 1; min-width: 240px; display:flex; gap:8px; }
  .search input { flex:1; background: var(--panel2); border:1px solid var(--line); color: var(--text); padding: 10px 14px; border-radius: 8px; font-size: 15px; }
  .search input:focus { outline:none; border-color: var(--accent); }
  button { background: var(--panel2); border: 1px solid var(--line); color: var(--text); padding: 8px 14px; border-radius: 8px; cursor: pointer; font-size: 13px; }
  button:hover { background: #2a303d; }
  button.primary { background: var(--primary-bg); border-color: var(--primary-bg); color:#fff; }
  button.primary:hover { background: var(--primary-bg-hover); }
  button:disabled { opacity: 0.5; cursor: not-allowed; }
  #pfLink { background: var(--panel2); border: 1px solid var(--line); color: var(--text); padding: 8px 14px; border-radius: 8px; font-size: 13px; text-decoration: none; cursor: grab; }
  #pfLink:hover { background: #2a303d; }
  .pill { background: var(--panel2); border: 1px solid var(--line); padding: 4px 10px; border-radius: 999px; font-size: 12px; color: var(--mute); }
  .pill .num { color: var(--text); font-weight: 600; }
  .pill.ok .num { color: var(--ok); }
  .pill.warn .num { color: var(--warn); }
  .pill.err .num { color: var(--err-text); }
  main { padding: 18px; }
  .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 14px; }
  .card { background: var(--panel); border: 1px solid var(--line); border-radius: 10px; overflow: hidden; display:flex; flex-direction:column; transition: transform 0.1s; }
  .card:hover { transform: translateY(-2px); border-color: var(--accent); }
  .card .imgwrap { aspect-ratio: 1; background:#0a0c10; display:flex; align-items:center; justify-content:center; overflow:hidden; cursor: zoom-in; }
  .card img { width:100%; height:100%; object-fit: cover; }
  /* A fixed photo beside its kept original (Show: Fixed photos, with their originals). */
  .card .imgwrap.pair { display: grid; grid-template-columns: 1fr 1fr; gap: 2px; align-items: stretch; cursor: pointer; }
  .card .imgwrap.pair figure { position: relative; margin: 0; min-width: 0; overflow: hidden; }
  .card .imgwrap.pair figcaption { position: absolute; left: 4px; bottom: 4px; background: rgba(0,0,0,0.85); color: #fff; font-size: 11px; padding: 1px 6px; border-radius: 4px; }
  fieldset.b-engine { border: 1px solid var(--line); border-radius: 8px; padding: 6px 12px 10px; margin: 10px 0 4px; }
  fieldset.b-engine legend { padding: 0 6px; font-weight: 600; color: var(--text); font-size: 13px; }
  fieldset.b-engine label { display: flex; gap: 8px; align-items: baseline; margin: 6px 0; font-size: 13px; color: var(--text); }
  fieldset.b-engine label:has(input:disabled) { color: var(--mute); }
  .b-where { color: #8fb3ff; font-weight: 600; }
  .b-fal { display: flex; flex-direction: column; gap: 4px; margin: 6px 0 6px 24px; }
  .b-fal[hidden] { display: none; }
  fieldset.b-engine .b-fal label { margin: 0; }
  .b-rec { display: inline-block; font-size: 12px; font-weight: 600; padding: 0 7px; border-radius: 9px; background: #1f6f3a; color: #fff; }
  .card { position: relative; }
  .card.selected { border-color: var(--accent); outline: 2px solid var(--accent); }
  .card-tools { position: absolute; top: 8px; left: 8px; right: 8px; display: flex; justify-content: space-between; align-items: flex-start; opacity: 0; transition: opacity 0.12s; pointer-events: none; z-index: 2; }
  .card:hover .card-tools, .card.selected .card-tools { opacity: 1; pointer-events: auto; }
  .card-tools .sel { width: 20px; height: 20px; cursor: pointer; accent-color: var(--accent); }
  .card-tools .del { background: rgba(10,12,16,0.7); border: 1px solid var(--line); color: #fff; width: 28px; height: 28px; border-radius: 6px; padding: 0; font-size: 14px; line-height: 1; display: flex; align-items: center; justify-content: center; }
  .card-tools .del:hover { background: var(--err-bg); border-color: var(--err-bg); }
  .selbar { display: none; position: sticky; top: 57px; z-index: 9; background: var(--panel); border-bottom: 1px solid var(--line); padding: 10px 18px; align-items: center; gap: 12px; }
  .selbar.show { display: flex; }
  .selbar .sel-count { font-weight: 600; }
  .selbar .sel-spacer { flex: 1; }
  .selbar button.danger { background: var(--err-bg); border-color: var(--err-bg); color: #fff; }
  .selbar button.danger:hover { filter: brightness(1.1); }
  dialog.lightbox .lb-del-btn { background: rgba(0,0,0,0.75); color:#fff; border:none; border-radius: 20px; padding: 8px 14px; cursor: pointer; font-size: 13px; }
  dialog.lightbox .lb-del-btn:hover { background: var(--err-bg); }
  .card .meta { padding: 10px 12px; font-size: 12px; color: var(--mute); }
  .card .desc { color: var(--text); font-size: 13px; line-height: 1.4; max-height: 3.6em; overflow: hidden; }
  .card .path { font-size: 11px; color: var(--mute); margin-top: 6px; word-break: break-all; opacity: 0.7; }
  /* A photo a fix replaced (lib/Fixes.php): a mark on its picture, and what was done under it. */
  .card .imgwrap { position: relative; }
  .card .fix-mark { position: absolute; right: 6px; bottom: 6px; background: rgba(0,0,0,0.85); color: #fff; font-size: 11px; font-weight: 600; padding: 2px 8px; border-radius: 10px; pointer-events: none; }
  /* Details off (the gallery switch): the photos only. */
  .grid.no-details .card .meta { display: none; }
  .card .fixes { color: var(--accent); font-size: 12px; line-height: 1.35; margin-top: 6px; max-height: 2.7em; overflow: hidden; }
  .lb-details .lb-fix { color: var(--text); }
  .card mark { background: rgba(91, 141, 239, 0.35); color: #fff; padding: 0 2px; border-radius: 3px; }
  .empty { text-align:center; color: var(--mute); padding: 60px 20px; }
  /* View bar (order + grouping) and the group headings inside the grid */
  .viewbar { display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin: 0 0 14px; color: var(--mute); font-size: 13px; }
  .viewbar label { display: inline; margin: 0; font-size: 13px; color: var(--mute); }
  .viewbar select { width: auto; background: var(--panel2); color: var(--text); border: 1px solid var(--line); border-radius: 6px; padding: 5px 8px; font-size: 13px; }
  .viewbar select:focus-visible, .more-btn:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
  .viewbar .viewbar-gap { width: 10px; }
  .viewbar .viewbar-count { margin-left: auto; }
  .viewbar .viewbar-btn { padding: 5px 12px; font-size: 13px; }
  .viewbar .viewbar-btn:disabled { opacity: 1; color: var(--mute); }
  .group-head { grid-column: 1 / -1; margin: 14px 0 0; font-size: 16px; font-weight: 600; color: var(--text); display:flex; align-items:baseline; gap:10px; border-bottom: 1px solid var(--line); padding-bottom: 6px; }
  .group-head:first-child { margin-top: 0; }
  .group-head .group-count { font-size: 12px; font-weight: 400; color: var(--mute); }
  .group-head label { display: flex; align-items: center; gap: 10px; margin: 0; cursor: pointer; font: inherit; color: inherit; }
  .group-head .group-sel { width: 18px; height: 18px; margin: 0; accent-color: var(--accent); cursor: pointer; }
  .viewbar .viewbar-sel { display: flex; align-items: center; gap: 6px; }
  /* Photos / Videos switch: one segmented control; the chosen one is the primary blue (white 4.7:1). */
  .media-switch { display: inline-flex; border: 1px solid var(--line); border-radius: 8px; overflow: hidden; }
  .media-switch[hidden] { display: none; }
  .media-switch button { border: 0; border-radius: 0; padding: 5px 12px; font-size: 13px; background: var(--panel2); color: var(--text); }
  .media-switch button + button { border-left: 1px solid var(--line); }
  .media-switch button[aria-pressed="true"] { background: var(--primary-bg); color: #fff; font-weight: 600; }
  .media-switch button:focus-visible { outline: 2px solid var(--accent); outline-offset: -2px; }
  /* Slideshow: two picture layers, the next one coming in over the last (the transition). */
  dialog.slideshow { width: 100vw; height: 100vh; max-width: 100vw; max-height: 100vh; margin: 0; padding: 0; border: 0; background: #000; color: #fff; overflow: hidden; }
  dialog.slideshow::backdrop { background: #000; }
  dialog.slideshow.idle, dialog.slideshow.idle * { cursor: none; }
  .ss-stage { position: absolute; inset: 0; overflow: hidden; perspective: 1800px; }
  /* Each transition: a layer's own style is where the next photo starts, .on where it ends,
     .out where the last one goes. data-t on the dialog names the transition (per photo with
     Random). Only opacity, transform, clip-path and filter move: the graphics card does them. */
  .ss-layer { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; opacity: 0;
    will-change: opacity, transform; backface-visibility: hidden; --d: 1s;
    transition: opacity var(--d) ease-in-out, transform var(--d) cubic-bezier(.45,.05,.35,1), clip-path var(--d) ease-in-out, filter var(--d) ease-in-out; }
  .ss-layer img { max-width: 100%; max-height: 100%; object-fit: contain; transform-origin: center; will-change: transform; }
  .ss-layer.on { opacity: 1; z-index: 2; }
  .ss-layer.out { z-index: 1; }
  .ss-layer.prep { transition: none !important; }
  dialog.slideshow[data-t="none"] .ss-layer { transition: none; }
  /* Fade through black: the last one goes, then the next one comes. */
  dialog.slideshow[data-t="black"] .ss-layer { --d: 0.6s; }
  dialog.slideshow[data-t="black"] .ss-layer.on { transition-delay: 0.6s; }
  /* Slides: the next one pushes the last one out. */
  dialog.slideshow[data-t^="slide-"] .ss-layer { opacity: 1; }
  dialog.slideshow[data-t="slide-left"] .ss-layer { transform: translateX(100%); }
  dialog.slideshow[data-t="slide-right"] .ss-layer { transform: translateX(-100%); }
  dialog.slideshow[data-t="slide-up"] .ss-layer { transform: translateY(100%); }
  dialog.slideshow[data-t="slide-down"] .ss-layer { transform: translateY(-100%); }
  dialog.slideshow[data-t^="slide-"] .ss-layer.on { transform: none; }
  dialog.slideshow[data-t="slide-left"] .ss-layer.out { transform: translateX(-100%); }
  dialog.slideshow[data-t="slide-right"] .ss-layer.out { transform: translateX(100%); }
  dialog.slideshow[data-t="slide-up"] .ss-layer.out { transform: translateY(-100%); }
  dialog.slideshow[data-t="slide-down"] .ss-layer.out { transform: translateY(100%); }
  /* Cover, wipe, circle: the next one comes over the last one, which stays put. */
  dialog.slideshow[data-t="cover"] .ss-layer { opacity: 1; transform: translateX(100%); }
  dialog.slideshow[data-t="cover"] .ss-layer.on, dialog.slideshow[data-t="cover"] .ss-layer.out { transform: none; }
  dialog.slideshow[data-t="wipe"] .ss-layer { opacity: 1; clip-path: inset(0 100% 0 0); }
  dialog.slideshow[data-t="wipe"] .ss-layer.on, dialog.slideshow[data-t="wipe"] .ss-layer.out { clip-path: inset(0 0 0 0); }
  dialog.slideshow[data-t="circle"] .ss-layer { opacity: 1; clip-path: circle(0% at 50% 50%); }
  dialog.slideshow[data-t="circle"] .ss-layer.on, dialog.slideshow[data-t="circle"] .ss-layer.out { clip-path: circle(75% at 50% 50%); }
  /* Zoom in, zoom out, blur: fading while growing, shrinking or coming into focus. */
  dialog.slideshow[data-t="zoom-in"] .ss-layer { transform: scale(1.3); }
  dialog.slideshow[data-t="zoom-in"] .ss-layer.out { transform: scale(0.85); }
  dialog.slideshow[data-t="zoom-out"] .ss-layer { transform: scale(0.7); }
  dialog.slideshow[data-t="zoom-out"] .ss-layer.out { transform: scale(1.25); }
  dialog.slideshow[data-t^="zoom-"] .ss-layer.on { transform: none; }
  dialog.slideshow[data-t="blur"] .ss-layer { filter: blur(28px); }
  dialog.slideshow[data-t="blur"] .ss-layer.on { filter: none; }
  /* Flip: the last one turns away, then the next one turns in. */
  dialog.slideshow[data-t="flip"] .ss-layer { --d: 0.55s; opacity: 1; transform: rotateY(-90deg); }
  dialog.slideshow[data-t="flip"] .ss-layer.on { transform: none; transition-delay: 0.55s; }
  dialog.slideshow[data-t="flip"] .ss-layer.out { transform: rotateY(90deg); }
  /* Ken Burns: a cross-fade, then a slow zoom and pan (a different one each photo) while it shows. */
  dialog.slideshow[data-t="kenburns"] .ss-layer { --d: 1.4s; }
  dialog.slideshow[data-t="kenburns"] .ss-layer.on img, dialog.slideshow[data-t="kenburns"] .ss-layer.out img { animation: ss-kb var(--ss-kb, 7s) linear forwards; }
  @keyframes ss-kb { from { transform: scale(var(--kb-s0, 1)) translate(var(--kb-x0, 0), var(--kb-y0, 0)); } to { transform: scale(var(--kb-s1, 1.15)) translate(var(--kb-x1, 0), var(--kb-y1, 0)); } }
  #ssVideo { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: contain; z-index: 2; background: #000; }
  .ss-caption { position: absolute; left: 0; right: 0; bottom: 16px; z-index: 3; transition: bottom 0.4s; text-align: center; padding: 10px 24px; font-size: 16px; line-height: 1.4; text-shadow: 0 1px 3px #000; background: linear-gradient(transparent, rgba(0,0,0,0.75) 40%); }
  .ss-caption:empty { display: none; }
  .ss-caption .ss-where { display: block; font-size: 13px; color: #d6dae3; margin-top: 4px; }
  .ss-bar { position: absolute; left: 50%; bottom: 14px; transform: translateX(-50%); z-index: 4; display: flex; gap: 8px; align-items: center; flex-wrap: wrap; justify-content: center; width: max-content; max-width: calc(100vw - 24px);
    background: rgba(18,20,26,0.92); border: 1px solid #2a3140; border-radius: 12px; padding: 8px 12px; font-size: 13px; transition: opacity 0.4s; }
  dialog.slideshow.idle .ss-bar { opacity: 0; pointer-events: none; }
  .ss-bar label { display: inline-flex; gap: 6px; align-items: center; margin: 0; color: #e6e8ee; font-size: 13px; }
  .ss-bar select { width: auto; padding: 4px 6px; font-size: 13px; }
  .ss-bar button { padding: 5px 12px; }
  .ss-bar #ssPrev, .ss-bar #ssNext, .ss-bar #ssPlay { min-width: 40px; font-size: 16px; }
  .ss-count { color: #c3c9d4; min-width: 5.5em; text-align: center; }
  /* A video in the grid: a round play button in the middle, its length in the corner. */
  .card .vid-play { position: absolute; left: 50%; top: 50%; width: 54px; height: 54px; margin: -27px 0 0 -27px; border-radius: 50%; background: rgba(0,0,0,0.6); border: 2px solid #fff; pointer-events: none; }
  .card .vid-play::after { content: ''; position: absolute; left: 20px; top: 15px; border-style: solid; border-width: 11px 0 11px 18px; border-color: transparent transparent transparent #fff; }
  .card .imgwrap:hover .vid-play { background: rgba(0,0,0,0.8); }
  .more-wrap { text-align: center; padding: 22px 0 8px; }
  dialog.settings { background: var(--panel); color: var(--text); border: 1px solid var(--line); border-radius: 12px; padding: 0; max-width: 780px; width: 94%; }
  /* Settings: tabs, each sized to fit without scrolling; the body keeps one height so the
     dialog does not jump between tabs (it only scrolls in a window too small for it). */
  dialog.settings[open] { display: flex; flex-direction: column; max-height: calc(100vh - 24px); overflow: hidden; }
  dialog.settings form { display: flex; flex-direction: column; flex: 1 1 auto; min-height: 0; }
  dialog.settings .dlg-head { padding: 10px 20px; }
  dialog.settings .dlg-foot { padding: 10px 20px; }
  dialog.settings .dlg-body { flex: 0 1 auto; height: 520px; min-height: 0; overflow-y: auto; padding: 12px 20px; }
  .set-tabs { display: flex; gap: 2px; padding: 0 14px; border-bottom: 1px solid var(--line); flex-wrap: wrap; }
  .set-tabs button { background: transparent; border: none; border-bottom: 3px solid transparent; border-radius: 0; padding: 10px 12px; color: var(--mute); font-size: 13px; }
  .set-tabs button:hover { color: var(--text); background: var(--panel2); }
  .set-tabs button[aria-selected="true"] { color: #c7d8ff; background: #1b2a45; border-bottom-color: var(--accent); }
  .set-tabs button:focus-visible, .set-more summary:focus-visible { outline: 2px solid #9dbcff; outline-offset: 2px; }
  .set-pane .first { margin-top: 0; }
  .set-pane textarea { min-height: 70px; }
  .set-row { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-top: 10px; }
  .set-row.nowrap { flex-wrap: nowrap; margin-top: 0; }
  /* Settings > Pets: one row per pet. */
  .pet-head, .pet-row { display: grid; grid-template-columns: 9em 1fr 7em 7em auto; gap: 6px; align-items: center; }
  .pet-head { margin-top: 12px; font-size: 12px; color: var(--mute); }
  .pet-row { margin-top: 6px; }
  .pet-row input[type=number] { padding: 8px 6px; }
  .set-inline-btn { margin-top: 8px; }
  .set-pane label.set-check.spaced { margin-top: 12px; }
  .set-checks { display: flex; flex-direction: column; gap: 6px; margin-top: 14px; }
  .set-checks label, label.set-check { display: flex; align-items: center; gap: 8px; margin: 0; font-size: 13px; color: var(--text); }
  input.narrow { width: 140px; }
  .set-more { margin-top: 10px; }
  .set-more summary { cursor: pointer; color: #9dbcff; font-size: 12px; padding: 2px 0; }
  .set-more[open] summary { margin-bottom: 6px; }
  .set-danger { margin-top: 22px; padding-top: 14px; border-top: 1px solid var(--line); }
  dialog.settings .local-check { margin-top: 8px; padding: 8px 12px; }
  dialog.settings .local-check .lc-row { margin: 2px 0; }
  dialog.settings .local-check .lc-last { margin-top: 6px; }
  dialog.settings::backdrop { background: rgba(0,0,0,0.6); }
  .dlg-head { padding: 16px 20px; border-bottom: 1px solid var(--line); display:flex; justify-content:space-between; align-items:center; }
  .dlg-head h2 { margin: 0; font-size: 16px; }
  .dlg-body { padding: 18px 20px; }
  .dlg-foot { padding: 12px 20px; border-top: 1px solid var(--line); display:flex; gap:10px; justify-content:flex-end; }
  label { display:block; font-size: 12px; color: var(--mute); margin: 14px 0 6px; }
  textarea, select, input[type=text], input[type=password], input[type=number] { width:100%; background: var(--panel2); border:1px solid var(--line); color: var(--text); padding: 8px 10px; border-radius: 6px; font: inherit; }
  textarea { min-height: 80px; resize: vertical; font-family: ui-monospace, Consolas, monospace; font-size: 12px; }
  .hint { font-size: 11px; color: var(--mute); margin-top: 4px; }
  .toast { position: fixed; bottom: 20px; right: 20px; background: var(--panel); border: 1px solid var(--line); padding: 12px 18px; border-radius: 8px; z-index: 100; max-width: 400px; opacity: 0; transition: opacity 0.2s; pointer-events:none; }
  .toast.show { opacity: 1; pointer-events: auto; }
  /* Shown as a popover so it sits above any open dialog (Fix blur, Enhance, Clean up). */
  .toast[popover] { inset: auto 20px 20px auto; margin: 0; color: var(--text); overflow: visible; }
  .toast.ok { border-color: var(--ok); }
  .toast.err { border-color: var(--err); }
  dialog.lightbox { background: transparent; border: none; padding: 0; width: 100vw; height: 100vh; max-width: none; max-height: none; margin: 0; top: 0; left: 0; }
  dialog.lightbox[open] { display: flex; align-items: center; justify-content: center; }
  dialog.lightbox::backdrop { background: rgba(0,0,0,0.95); }
  dialog.lightbox img { max-width: 100vw; max-height: 100vh; object-fit: contain; cursor: zoom-out; }
  dialog.lightbox img.lb-pending { visibility: hidden; }
  /* A video fills the space above the description (small old clips too, as a player would) so
     its own controls are not under the description. */
  dialog.lightbox video { width: 100vw; height: calc(100vh - 280px); align-self: flex-start; margin-top: 56px; object-fit: contain; background: transparent; outline: none; }
  .card .vid-badge { position: absolute; left: 6px; bottom: 6px; background: rgba(0,0,0,0.85); color: #fff; font-size: 11px; font-weight: 600; padding: 2px 8px; border-radius: 10px; pointer-events: none; }
  dialog.lightbox .lb-status { position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); color: #fff; background: rgba(0,0,0,0.75); padding: 10px 16px; border-radius: 8px; font-size: 14px; display: none; pointer-events: none; }
  dialog.lightbox .lb-status.show { display: block; }
  dialog.lightbox .lb-meta { position: absolute; bottom: 0; left: 0; right: 0; color: #fff; padding: 14px 20px 18px; background: linear-gradient(transparent, rgba(0,0,0,0.85) 30%); transition: opacity 0.2s; }
  dialog.lightbox.no-meta .lb-meta { opacity: 0; pointer-events: none; }
  dialog.lightbox .lb-meta .desc { font-size: 15px; line-height: 1.4; max-width: 900px; }
  dialog.lightbox .lb-meta .tags { font-size: 12px; color: #bbb; margin-top: 6px; }
  dialog.lightbox .lb-meta .lb-details { font-size: 12px; color: #ddd; margin-top: 6px; line-height: 1.5; }
  dialog.lightbox .lb-meta .lb-restore-btn { margin-left: 6px; padding: 2px 10px; font-size: 12px; background: rgba(0,0,0,0.6); color: #fff; border: 1px solid #b3bbc8; border-radius: 12px; cursor: pointer; }
  dialog.lightbox .lb-meta .lb-restore-btn.confirm-armed { background: var(--err-bg); border-color: #f87171; }
  dialog.lightbox .lb-nav { position: absolute; top: 50%; transform: translateY(-50%); width: 44px; height: 80px; background: rgba(0,0,0,0.45); color: #fff; border: none; cursor: pointer; font-size: 28px; opacity: 0.6; transition: opacity 0.15s; user-select: none; }
  dialog.lightbox .lb-nav:hover { opacity: 1; background: rgba(0,0,0,0.7); }
  dialog.lightbox .lb-prev { left: 0; border-radius: 0 6px 6px 0; }
  dialog.lightbox .lb-next { right: 0; border-radius: 6px 0 0 6px; }
  dialog.lightbox .lb-counter { position: absolute; top: 16px; left: 20px; color: #fff; background: rgba(0,0,0,0.75); padding: 4px 10px; border-radius: 12px; font-size: 12px; }
  dialog.lightbox .lb-close { color: #fff; background: rgba(0,0,0,0.75); border: none; width: 36px; height: 36px; border-radius: 50%; cursor: pointer; font-size: 22px; line-height: 1; }
  dialog.lightbox .lb-close:hover { background: rgba(0,0,0,0.8); }
  dialog.lightbox .lb-edit-btn { background: rgba(0,0,0,0.75); color:#fff; border:none; border-radius: 20px; padding: 8px 14px; cursor: pointer; font-size: 13px; }
  dialog.lightbox .lb-edit-btn:hover { background: rgba(0,0,0,0.8); }
  dialog.lightbox .lb-edit-btn.dirty { background: var(--warn); color: #1a1107; }
  dialog.lightbox .lb-editor { position: absolute; top: 60px; right: 20px; left: 20px; bottom: 20px; background: rgba(20,24,32,0.97); border: 1px solid var(--line); border-radius: 12px; padding: 18px 22px; color: var(--text); overflow-y: auto; display: none; max-width: 720px; margin: 0 auto; }
  dialog.lightbox .lb-editor.open { display: block; }
  dialog.lightbox .lb-editor h3 { margin: 0 0 12px; font-size: 16px; }
  dialog.lightbox .lb-editor label { display:block; font-size: 12px; color: var(--mute); margin: 12px 0 4px; }
  dialog.lightbox .lb-editor textarea, dialog.lightbox .lb-editor input[type=text] { width: 100%; background: var(--panel2); border: 1px solid var(--line); color: var(--text); padding: 8px 10px; border-radius: 6px; font: inherit; }
  dialog.lightbox .lb-editor textarea { min-height: 60px; resize: vertical; }
  dialog.lightbox .lb-editor .edit-actions { margin-top: 16px; display: flex; gap: 10px; justify-content: flex-end; }
  dialog.lightbox .lb-editor .manual-badge { color: var(--warn); font-size: 11px; margin-left: 8px; }
  dialog.lightbox .lb-editor .reset-btn { background: transparent; color: var(--mute); border: 1px solid var(--line); padding: 6px 12px; border-radius: 6px; cursor: pointer; font-size: 12px; margin-right: auto; }
  dialog.lightbox .lb-editor .reset-btn:hover { color: var(--err-text); border-color: var(--err-text); }
  /* ==== Enhance (lightbox button + enhance view) ====
     Contrast (WCAG AA): text #e6e8ee on #181c24 13.9:1, #b3bbc8 on #181c24 9.0:1, on #21262f 8.1:1;
     control borders #7c8597 on #181c24 4.6:1 (disabled #6b7487 3.6:1; the red button has a #f87171 edge,
     6.0:1); white on the over-photo labels and the lightbox button (black 75%+) >= 10:1. */
  dialog.lightbox .lb-enh-btn { background: rgba(0,0,0,0.75); color: #fff; border: none; border-radius: 20px; padding: 8px 14px; cursor: pointer; font-size: 13px; }
  dialog.lightbox .lb-enh-btn:hover { background: rgba(0,0,0,0.92); }
  dialog.lightbox .lb-enh-btn:focus-visible { outline: 2px solid #9dbcff; outline-offset: 2px; }
  dialog.lightbox .lb-fix-btn { background: rgba(0,0,0,0.75); color: #fff; border: none; border-radius: 20px; padding: 8px 14px; cursor: pointer; font-size: 13px; }
  dialog.lightbox .lb-fix-btn:hover { background: rgba(0,0,0,0.92); }
  dialog.lightbox .lb-fix-btn:focus-visible { outline: 2px solid #9dbcff; outline-offset: 2px; }
  dialog.lightbox .lb-flip-btn { background: rgba(0,0,0,0.75); color: #fff; border: none; border-radius: 20px; padding: 8px 14px; cursor: pointer; font-size: 13px; }
  dialog.lightbox .lb-flip-btn:hover { background: rgba(0,0,0,0.92); }
  dialog.lightbox .lb-flip-btn:focus-visible { outline: 2px solid #9dbcff; outline-offset: 2px; }
  dialog.lightbox .lb-flip-btn:disabled { opacity: 0.6; cursor: wait; }
  dialog.lightbox .lb-rot-btn { width: 36px; height: 36px; padding: 0; border-radius: 50%; background: rgba(0,0,0,0.75); color: #fff; border: none; cursor: pointer; font-size: 20px; line-height: 1; }
  dialog.lightbox .lb-rot-btn:hover { background: rgba(0,0,0,0.92); }
  dialog.lightbox .lb-rot-btn:focus-visible { outline: 2px solid #9dbcff; outline-offset: 2px; }
  dialog.lightbox .lb-rot-btn:disabled { opacity: 0.6; cursor: wait; }
  dialog.lightbox .lb-enl-btn { background: rgba(0,0,0,0.75); color: #fff; border: none; border-radius: 20px; padding: 8px 14px; cursor: pointer; font-size: 13px; }
  dialog.lightbox .lb-enl-btn:hover { background: rgba(0,0,0,0.92); }
  dialog.lightbox .lb-enl-btn:focus-visible { outline: 2px solid #9dbcff; outline-offset: 2px; }
  dialog.lightbox .lb-share-btn { background: rgba(0,0,0,0.75); color: #fff; border: none; border-radius: 20px; padding: 8px 14px; cursor: pointer; font-size: 13px; }
  dialog.lightbox .lb-share-btn:hover { background: rgba(0,0,0,0.92); }
  dialog.lightbox .lb-share-btn:focus-visible { outline: 2px solid #9dbcff; outline-offset: 2px; }
  /* The viewer's buttons in one row from the top right, so one that is hidden (Enlarge on large
     photos, Delete from Clean up) leaves no gap. The row itself lets clicks through to the photo. */
  dialog.lightbox .lb-tools { position: absolute; top: 16px; right: 20px; left: 120px; display: flex; flex-wrap: wrap; justify-content: flex-end; align-items: center; gap: 8px; pointer-events: none; }
  dialog.lightbox .lb-tools > * { pointer-events: auto; }
  dialog.lightbox .lb-tools > [hidden] { display: none; }
  dialog.enhance { position: fixed; inset: 0; width: 100vw; height: 100vh; max-width: none; max-height: none; margin: 0; padding: 0; border: none; background: #0b0d11; color: var(--text); }
  dialog.enhance[open] { display: flex; }
  dialog.enhance::backdrop { background: rgba(0,0,0,0.9); }
  .enh-wrap { display: flex; width: 100%; height: 100%; min-height: 0; }
  .enh-stage { flex: 1; min-width: 0; min-height: 0; position: relative; display: flex; align-items: center; justify-content: center; padding: 16px; }
  .enh-frame { position: relative; --split: 50%; touch-action: none; cursor: ew-resize; user-select: none; overflow: hidden; }
  /* The frame shows the crop's window of the photo: .enh-view is the whole photo, sized and moved
     so the window fills the frame (enhApplyView). --clip is the split in the canvas's own width. */
  .enh-view { position: absolute; left: 0; top: 0; width: 100%; height: 100%; }
  .enh-frame img, .enh-frame canvas, .enh-frame svg { position: absolute; inset: 0; width: 100%; height: 100%; display: block; }
  .enh-frame canvas { clip-path: inset(0 0 0 var(--clip, var(--split))); }
  .enh-frame.show-before canvas, .enh-frame.show-before .enh-divider, .enh-frame.show-before .enh-tag-after { visibility: hidden; }
  .enh-divider { position: absolute; top: 0; bottom: 0; left: var(--split); width: 2px; margin-left: -1px; background: #fff; box-shadow: 0 0 0 1px rgba(0,0,0,0.85); pointer-events: none; }
  .enh-tag { position: absolute; top: 8px; padding: 3px 8px; border-radius: 4px; background: rgba(0,0,0,0.78); color: #fff; font-size: 12px; pointer-events: none; }
  .enh-tag-before { left: 8px; }
  .enh-tag-after { right: 8px; }
  .enh-busy { position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%); background: rgba(0,0,0,0.85); color: #fff; padding: 10px 16px; border-radius: 8px; font-size: 14px; display: none; }
  .enh-busy.show { display: block; }
  .enh-panel { width: 440px; flex: none; background: var(--panel); border-left: 1px solid var(--line); overflow-y: auto; padding: 0 18px 14px; }
  .enh-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; position: sticky; top: 0; background: var(--panel); padding: 12px 0 6px; z-index: 1; }
  .enh-head h2 { margin: 0; font-size: 17px; }
  .enh-name { font-size: 12px; color: #b3bbc8; word-break: break-all; margin: 0 0 10px; }
  .enh-panel button { border-color: #7c8597; }
  .enh-panel button:focus-visible, .enh-panel input:focus-visible { outline: 2px solid #9dbcff; outline-offset: 2px; }
  .enh-panel button:disabled { opacity: 1; color: #b3bbc8; background: #21262f; border-color: #6b7487; }
  .enh-panel button.primary:disabled { background: #21262f; border-color: #6b7487; color: #b3bbc8; }
  .enh-panel button.danger { background: var(--err-bg); border-color: #f87171; color: #fff; }
  .enh-panel button.danger:hover { background: #a82020; }
  .enh-close { width: 34px; height: 34px; padding: 0; font-size: 20px; line-height: 1; border-radius: 50%; }
  .enh-section { border-top: 1px solid var(--line); padding: 8px 0 2px; }
  .enh-buttons { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 6px; }
  .enh-row { display: grid; grid-template-columns: 1fr auto; align-items: center; gap: 0 8px; margin: 4px 0 8px; }
  /* The six sliders in two columns, so the whole panel fits a normal window without scrolling. */
  #enhSliders { display: grid; grid-template-columns: 1fr 1fr; column-gap: 20px; }
  #enhSliders .enh-note { grid-column: 1 / -1; margin-top: 0; }
  .enh-row label { margin: 0; font-size: 13px; color: var(--text); }
  .enh-row output { font-variant-numeric: tabular-nums; font-size: 13px; color: var(--text); min-width: 3.2em; text-align: right; }
  .enh-row input[type=range] { grid-column: 1 / -1; width: 100%; margin: 4px 0 0; accent-color: var(--accent); }
  .enh-row .enh-ends { grid-column: 1 / -1; display: flex; justify-content: space-between; font-size: 11px; color: #b3bbc8; }
  .enh-note, .enh-hint { font-size: 12px; color: #b3bbc8; line-height: 1.45; margin: 4px 0 10px; }
  .enh-hint.warn { color: #fbbf72; }
  .enh-save-row { display: flex; gap: 8px; margin-top: 6px; }
  .enh-save-row button { flex: 1; padding: 10px 14px; font-size: 14px; }
  .enh-status { font-size: 13px; margin: 10px 0 0; color: var(--text); min-height: 1.4em; }
  .enh-status.err { color: var(--err-text); }
  /* Crop and spots (1.0.42). While cropping or removing spots the photo shows the result whole
     (no split); the box and handles are white with a black edge, readable on any photo. */
  .enh-frame.mode-crop, .enh-frame.mode-spots { cursor: crosshair; }
  .enh-frame.mode-crop canvas, .enh-frame.mode-spots canvas { clip-path: none; }
  .enh-frame.mode-crop .enh-divider, .enh-frame.mode-spots .enh-divider,
  .enh-frame.mode-crop .enh-tag, .enh-frame.mode-spots .enh-tag { display: none; }
  .enh-frame.mode-spots.show-before canvas { visibility: hidden; }
  .enh-cropbox { position: absolute; border: 1px solid #fff; box-shadow: 0 0 0 1px rgba(0,0,0,0.85), 0 0 0 9999px rgba(0,0,0,0.55); cursor: move; }
  .enh-cropbox[hidden] { display: none; }
  .enh-cropbox::before, .enh-cropbox::after { content: ''; position: absolute; pointer-events: none; border: 0 solid rgba(255,255,255,0.45); }
  .enh-cropbox::before { left: 33.33%; right: 33.33%; top: 0; bottom: 0; border-width: 0 1px; }
  .enh-cropbox::after { top: 33.33%; bottom: 33.33%; left: 0; right: 0; border-width: 1px 0; }
  .enh-handle { position: absolute; width: 16px; height: 16px; margin: -8px 0 0 -8px; background: #fff; border: 1px solid #000; border-radius: 3px; z-index: 1; }
  .enh-handle[data-h="nw"] { left: 0; top: 0; cursor: nwse-resize; }
  .enh-handle[data-h="n"] { left: 50%; top: 0; cursor: ns-resize; }
  .enh-handle[data-h="ne"] { left: 100%; top: 0; cursor: nesw-resize; }
  .enh-handle[data-h="e"] { left: 100%; top: 50%; cursor: ew-resize; }
  .enh-handle[data-h="se"] { left: 100%; top: 100%; cursor: nwse-resize; }
  .enh-handle[data-h="s"] { left: 50%; top: 100%; cursor: ns-resize; }
  .enh-handle[data-h="sw"] { left: 0; top: 100%; cursor: nesw-resize; }
  .enh-handle[data-h="w"] { left: 0; top: 50%; cursor: ew-resize; }
  .enh-spots { pointer-events: none; overflow: visible; }
  .enh-spots[hidden] { display: none; }
  .enh-spots circle { fill: none; vector-effect: non-scaling-stroke; }
  .enh-spots circle.halo { stroke: rgba(0,0,0,0.85); stroke-width: 3.5px; }
  .enh-spots circle.ring { stroke: #fff; stroke-width: 1.5px; }
  .enh-spots circle.cursor { stroke: #ffd36b; stroke-width: 1.5px; stroke-dasharray: 4 3; }
  .enh-tool-head { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; }
  .enh-tool-head h3 { margin: 0 0 6px; font-size: 14px; color: var(--text); }
  .enh-tool-head output { font-size: 12px; color: #b3bbc8; font-variant-numeric: tabular-nums; }
  .enh-panel button[aria-pressed="true"] { background: var(--primary-bg); border-color: #9dbcff; color: #fff; }
  .enh-panel select { background: #21262f; color: var(--text); border: 1px solid #7c8597; border-radius: 6px; padding: 4px 6px; font-size: 13px; }
  .enh-panel select:focus-visible { outline: 2px solid #9dbcff; outline-offset: 2px; }
  @media (max-width: 820px) {
    .enh-wrap { flex-direction: column; }
    .enh-stage { flex: 1 1 55%; }
    .enh-panel { width: auto; flex: 1 1 45%; border-left: none; border-top: 1px solid var(--line); }
  }
  .indexbar { font-size:12px; color: var(--mute); }
  .indexbar progress { width: 140px; height: 6px; }
  .mode-banner { background: linear-gradient(135deg, #2a3140, #1e2530); border-bottom: 1px solid var(--line); padding: 10px 18px; color: var(--mute); font-size: 13px; display:flex; align-items:center; gap:10px; }
  .mode-banner.browse { background: linear-gradient(135deg, #1e2a3a, #1a2230); border-left: 3px solid var(--accent); }
  .mode-banner.index { background: linear-gradient(135deg, #1f2e22, #1a2520); border-left: 3px solid var(--ok); }
  .mode-banner strong { color: var(--text); }
  .mode-banner code { background: var(--panel2); padding: 2px 6px; border-radius: 4px; font-size: 12px; color: var(--text); }
  .mode-banner a { color: var(--accent); text-decoration: none; }
  .mode-banner a:hover { text-decoration: underline; }
  .mode-banner .close { margin-left: auto; background: none; border: none; color: var(--mute); cursor: pointer; font-size: 18px; padding: 0 6px; }
  .auth-banner { background: linear-gradient(135deg, #3a2a1e, #2a1f18); border-bottom: 1px solid var(--warn); border-left: 3px solid var(--warn); padding: 10px 18px; color: #f5d29a; font-size: 13px; display:none; align-items:center; gap:10px; }
  .auth-banner.show { display: flex; }
  .auth-banner strong { color: #fff; }
  .auth-banner button.reauth { background: var(--warn); color: #1a1107; border: none; padding: 6px 14px; border-radius: 6px; cursor: pointer; font-weight: 600; }
  .auth-banner button.reauth:hover { filter: brightness(1.1); }
  /* Provider settings. Text colours on these panels: --text on #21262f / #1b2230 > 11:1. */
  .provider-panel { display: none; border: 1px solid var(--line); border-radius: 8px; padding: 2px 12px 12px; margin-top: 10px; background: var(--panel2); }
  .provider-panel.show { display: block; }
  .local-check { margin: 10px 0; padding: 10px 12px; border: 1px solid var(--line); border-radius: 8px; background: var(--panel); }
  .local-check .lc-row { display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin: 4px 0; color: var(--text); }
  .local-check .lc-label { color: var(--mute); min-width: 64px; }
  .local-check .lc-row button { padding: 4px 10px; }
  .local-check progress { width: 100%; margin: 6px 0; }
  .local-check .lc-verdict { color: var(--text); flex: 1; min-width: 240px; }
  .local-check .lc-last { margin-top: 8px; align-items: flex-start; flex-wrap: nowrap; }
  .local-check .lc-verdict.good { color: var(--ok); }
  .local-check .lc-verdict.slow { color: var(--warn); }
  .provider-note { font-size: 12px; color: var(--text); background: #1b2230; border-left: 3px solid #9dbcff; padding: 8px 10px; margin-top: 10px; border-radius: 4px; line-height: 1.45; }
  .provider-note.warn { border-left-color: var(--warn); }
  .provider-note ul { margin: 6px 0 6px 18px; padding: 0; }
  .provider-note li { margin: 3px 0; }
  .test-result { font-size: 12px; margin-top: 8px; color: var(--text); white-space: pre-wrap; }
  /* Update banner. #c7d8ff on #17233a is 11.6:1; #0b1220 on #9dbcff is 10.4:1 (WCAG AA). */
  .update-banner { background: #17233a; border-bottom: 1px solid var(--line); border-left: 3px solid #9dbcff; padding: 10px 18px; color: #c7d8ff; font-size: 13px; display:none; align-items:center; gap:10px; }
  .update-banner.show { display: flex; }
  .update-banner strong { color: #fff; }
  .update-banner button.upd { background: #9dbcff; color: #0b1220; border: none; padding: 6px 14px; border-radius: 6px; cursor: pointer; font-weight: 600; }
  .update-banner button.upd:hover { background: #b8cfff; }
  .update-banner .close { margin-left: auto; background: none; border: none; color: #c7d8ff; cursor: pointer; font-size: 18px; padding: 0 6px; }
  .version-tag { color: var(--mute); font-size: 12px; font-weight: 400; margin-left: 6px; }
  .pill.clickable { cursor: pointer; }
  .pill.clickable:hover { background: #2a303d; color: var(--text); }
  dialog.errors { background: var(--panel); color: var(--text); border: 1px solid var(--line); border-radius: 12px; padding: 0; max-width: 900px; width: 94%; max-height: 85vh; }
  dialog.errors::backdrop { background: rgba(0,0,0,0.6); }
  dialog.errors .dlg-body { max-height: 65vh; overflow-y: auto; }
  .err-tabs { display: flex; gap: 4px; border-bottom: 1px solid var(--line); margin: -6px 0 14px; }
  .err-tabs button { background: transparent; border: none; border-bottom: 2px solid transparent; padding: 10px 14px; color: var(--mute); border-radius: 0; font-size: 13px; }
  .err-tabs button.tab-active { color: var(--text); border-bottom-color: var(--accent); }
  .err-tabs button:hover { color: var(--text); background: transparent; }
  .err-item { display: grid; grid-template-columns: 72px 1fr auto; gap: 12px; padding: 10px; border: 1px solid var(--line); border-radius: 8px; margin-bottom: 8px; background: var(--panel2); align-items: center; }
  .err-item.acknowledged { opacity: 0.55; }
  .err-item img { width: 72px; height: 72px; object-fit: cover; border-radius: 4px; background: #0a0c10; cursor: zoom-in; }
  .err-item .err-info { min-width: 0; }
  .err-item .err-path { font-family: ui-monospace, Consolas, monospace; font-size: 11px; color: var(--mute); word-break: break-all; margin-bottom: 4px; }
  .err-item .err-msg { font-size: 12px; color: var(--err-text); white-space: pre-wrap; word-break: break-word; line-height: 1.4; }
  .err-item.acknowledged .err-msg { color: var(--mute); }
  .err-item .err-actions { display: flex; flex-direction: column; gap: 6px; }
  .err-item .err-actions button { padding: 5px 10px; font-size: 11px; white-space: nowrap; }
  .err-item .err-actions button.danger { color: var(--err-text); border-color: rgba(239,68,68,0.4); }
  .err-item .err-actions button.danger:hover { background: rgba(239,68,68,0.15); }
  .err-item .err-ack-badge { font-size: 10px; color: var(--mute); margin-left: 6px; padding: 1px 6px; border: 1px solid var(--line); border-radius: 8px; }
  .err-empty { text-align: center; padding: 40px 20px; color: var(--mute); }
  .err-summary { font-size: 12px; color: var(--mute); margin-bottom: 10px; display: flex; gap: 14px; align-items: center; }
  .err-summary label { display: inline-flex; align-items: center; gap: 6px; margin: 0; cursor: pointer; }
  .log-panel { position: fixed; right: 18px; bottom: 18px; width: min(720px, 92vw); max-height: 50vh; background: var(--panel); border: 1px solid var(--line); border-radius: 10px; box-shadow: 0 10px 30px rgba(0,0,0,0.5); display: none; flex-direction: column; z-index: 50; }
  .log-panel.open { display: flex; }
  .log-panel .log-head { padding: 8px 12px; border-bottom: 1px solid var(--line); display: flex; align-items: center; gap: 10px; }
  .log-panel .log-head strong { font-size: 13px; }
  .log-panel .log-head .log-spacer { flex: 1; }
  .log-panel .log-head label { display: inline-flex; align-items: center; gap: 5px; margin: 0; font-size: 11px; color: var(--mute); cursor: pointer; }
  .log-panel .log-head button { padding: 4px 9px; font-size: 11px; }
  .log-panel pre { margin: 0; padding: 10px 14px; flex: 1; overflow: auto; font: 11px/1.5 ui-monospace, Consolas, monospace; color: var(--text); background: #0a0c10; border-radius: 0 0 10px 10px; }
  .log-panel pre .ok { color: var(--ok); }
  .log-panel pre .err { color: var(--err-text); }
  .log-panel pre .mute { color: var(--mute); }

  /* ---- Clean up (review screen) ----
     WCAG AA on the panels: --text on --panel/--panel2 > 11:1; --mute (#9aa3b2) on them > 5.9:1;
     --ok (#4ade80) on --panel 10:1; --err-text on --panel 6:1; white on --err-bg 5.6:1;
     #c7d8ff on #1b2a45 (selected card, active tab) 10:1. Nothing is drawn over the photos. */
  dialog.cleanup { background: var(--bg); color: var(--text); border: 1px solid var(--line); border-radius: 12px; padding: 0; width: 96vw; max-width: 1500px; height: 92vh; max-height: none; overflow: hidden; }
  dialog.cleanup[open] { display: flex; flex-direction: column; }
  dialog.cleanup::backdrop { background: rgba(0,0,0,0.7); }
  .cleanup button:disabled { opacity: 1; color: var(--mute); background: var(--panel2); border-color: var(--line); }
  .cleanup button:focus-visible, .cleanup input:focus-visible, .cleanup select:focus-visible { outline: 2px solid #9dbcff; outline-offset: 2px; }
  .cu-head { background: var(--panel); border-bottom: 1px solid var(--line); padding: 12px 18px; display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
  .cu-head h2 { margin: 0; font-size: 17px; }
  .cu-status { color: var(--mute); font-size: 13px; flex: 1; min-width: 200px; }
  .cu-status strong { color: var(--text); }
  .cu-close { font-size: 20px; line-height: 1; padding: 4px 12px; }
  .cu-progress { display: flex; align-items: center; gap: 10px; padding: 8px 18px; background: var(--panel); border-bottom: 1px solid var(--line); font-size: 13px; color: var(--text); }
  .cu-progress[hidden] { display: none; }
  .cu-progress progress { width: 240px; height: 8px; }
  .cu-tabs { display: flex; gap: 4px; padding: 0 18px; background: var(--panel); border-bottom: 1px solid var(--line); flex-wrap: wrap; }
  .cu-tabs button { background: transparent; border: none; border-bottom: 3px solid transparent; border-radius: 0; padding: 10px 14px; color: var(--mute); font-size: 14px; }
  .cu-tabs button:hover { color: var(--text); background: var(--panel2); }
  .cu-tabs button[aria-selected="true"] { color: #c7d8ff; background: #1b2a45; border-bottom-color: var(--accent); }
  .cu-count { display: inline-block; min-width: 22px; margin-left: 6px; padding: 0 7px; border-radius: 10px; background: var(--panel2); border: 1px solid var(--line); color: var(--text); font-size: 12px; text-align: center; }
  .cu-controls { display: flex; align-items: center; gap: 16px; flex-wrap: wrap; padding: 10px 18px; background: var(--panel); border-bottom: 1px solid var(--line); font-size: 13px; color: var(--text); }
  .cu-controls[hidden] { display: none; }
  .cu-controls label { display: inline-flex; align-items: center; gap: 8px; margin: 0; font-size: 13px; color: var(--text); }
  .cu-controls input[type=range] { width: 200px; accent-color: var(--accent); }
  .cu-controls select { width: auto; }
  .cu-controls .hint { margin: 0; font-size: 12px; color: var(--mute); }
  .cu-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; padding: 10px 18px; border-bottom: 1px solid var(--line); background: var(--bg); }
  .cu-actions .spacer { flex: 1; }
  .cu-selcount { font-weight: 600; margin: 0 6px; }
  .cu-actions button.danger { background: var(--err-bg); border-color: var(--err-bg); color: #fff; }
  .cu-actions button.danger:hover { background: #a91f1f; border-color: #a91f1f; }
  .cu-actions button.danger.armed { background: #8e1717; border-color: #fff; }
  .cu-actions button.danger:disabled { background: var(--panel2); border-color: var(--line); color: var(--mute); }
  .cu-result { margin: 10px 18px 0; padding: 10px 14px; border: 1px solid var(--line); border-left: 3px solid var(--ok); border-radius: 8px; background: var(--panel); font-size: 13px; }
  .cu-result.has-fail { border-left-color: var(--err-text); }
  .cu-result[hidden] { display: none; }
  .cu-result ul { margin: 6px 0 0 18px; padding: 0; max-height: 120px; overflow: auto; }
  .cu-result li { color: var(--err-text); margin: 2px 0; word-break: break-all; }
  .cu-result .close { float: right; padding: 2px 8px; }
  .cu-body { flex: 1; overflow-y: auto; padding: 14px 18px; }
  .cu-explain { color: var(--mute); font-size: 12px; margin: 0 0 12px; }
  .cu-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 12px; }
  .cu-group { border: 1px solid var(--line); border-radius: 10px; padding: 10px; margin-bottom: 14px; background: var(--panel); }
  .cu-group-head { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; font-size: 13px; color: var(--text); margin-bottom: 8px; }
  .cu-group-head .muted { color: var(--mute); }
  .cu-group .cu-grid { grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); }
  .cu-card { background: var(--panel); border: 1px solid var(--line); border-radius: 10px; overflow: hidden; display: flex; flex-direction: column; }
  .cu-group .cu-card { background: var(--panel2); }
  .cu-card.selected { border-color: var(--accent); outline: 2px solid var(--accent); background: #1b2a45; }
  .cu-card.best { border-color: var(--ok); }
  .cu-thumb { display: block; padding: 0; border: none; border-radius: 0; background: #0a0c10; aspect-ratio: 4 / 3; overflow: hidden; cursor: zoom-in; width: 100%; }
  .cu-thumb:hover { background: #0a0c10; }
  .cu-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
  .cu-meta { padding: 8px 10px 10px; font-size: 12px; color: var(--mute); display: flex; flex-direction: column; gap: 5px; }
  .cu-pick { display: flex; align-items: center; gap: 8px; color: var(--text); font-size: 13px; margin: 0; cursor: pointer; }
  .cu-pick input { width: 18px; height: 18px; accent-color: var(--accent); margin: 0; }
  .cu-chips { display: flex; flex-wrap: wrap; gap: 4px; }
  .cu-chip { display: inline-block; padding: 1px 7px; border-radius: 9px; border: 1px solid var(--line); background: var(--bg); color: var(--text); font-size: 11px; }
  .cu-chip.ai { border-color: #6b5bd6; color: #d4ccff; }
  .cu-chip.best { border-color: var(--ok); color: var(--ok); font-weight: 600; }
  .cu-chip.kept { border-color: var(--warn); color: #fcd34d; }
  .cu-fix { align-self: flex-start; font-size: 12px; padding: 4px 10px; }
  /* Fix blur */
  dialog.deblur { width: 98vw; height: 96vh; max-width: none; max-height: none; padding: 0; border: 1px solid var(--line); border-radius: 12px; background: var(--panel); color: var(--text); overflow: hidden; }
  dialog.deblur[open] { display: flex; flex-direction: column; }
  dialog.deblur::backdrop { background: rgba(0,0,0,0.75); }
  .db-head { display: flex; align-items: center; gap: 12px; padding: 10px 14px; border-bottom: 1px solid var(--line); }
  .db-head h2 { margin: 0; font-size: 16px; }
  .db-name { flex: 1; min-width: 0; color: var(--mute); font-size: 13px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .db-close { background: transparent; border: none; color: var(--text); font-size: 22px; width: 36px; height: 36px; border-radius: 50%; cursor: pointer; padding: 0; }
  .db-close:hover { background: var(--panel2); }
  .db-viewbar { display: inline-flex; border: 1px solid var(--line); border-radius: 8px; overflow: hidden; flex: none; }
  .db-viewbar button { border: none; border-radius: 0; background: transparent; padding: 5px 10px; font-size: 12px; }
  .db-viewbar button[aria-pressed="true"] { background: var(--primary-bg); color: #fff; }
  .db-viewbar[hidden] { display: none; }
  .db-grid { flex: 1; min-height: 0; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px; padding: 6px; background: #0a0c10; }
  .db-grid[hidden] { display: none; }
  /* Each version: its name (and Use this) in a strip above, the picture as large as the pane
     allows, notes in a strip below; nothing covers the picture. Click a picture to see it alone,
     full size, and flip between the versions with the arrow keys. */
  .db-pane { position: relative; margin: 0; min-width: 0; min-height: 0; overflow: hidden; background: #000; border: 2px solid transparent; border-radius: 6px; display: grid; grid-template-columns: minmax(0, 1fr); grid-template-rows: auto minmax(0, 1fr) auto; }
  .db-pane[hidden], .db-pane.db-off { display: none; }
  .db-pane.picked { border-color: var(--accent); }
  .db-imgbox { position: relative; min-height: 0; overflow: hidden; cursor: zoom-in; }
  .db-grid.solo .db-imgbox { cursor: zoom-out; }
  .db-pane img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: contain; transform-origin: 50% 50%; }
  .db-pane figcaption { display: flex; align-items: center; gap: 8px; padding: 4px 8px; background: #12161d; min-height: 30px; min-width: 0; }
  .db-pane figcaption span { color: #fff; font-size: 12px; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .db-pick { margin-left: auto; flex: none; font-size: 12px; padding: 3px 10px; background: transparent; color: #fff; border: 1px solid #b3bbc8; border-radius: 12px; }
  .db-pick[aria-pressed="true"] { background: var(--primary-bg); border-color: var(--primary-bg); }
  .db-pick:disabled { opacity: 1; color: #b3bbc8; border-color: #6b7487; }
  .db-pane-note { background: #12161d; color: #e6e8ee; font-size: 12px; padding: 4px 8px; }
  .db-pane-note:empty { display: none; }
  .db-flip-name { padding: 5px 8px; font-size: 12px; color: var(--text); white-space: nowrap; }
  .db-compare { position: relative; flex: 1; min-height: 0; background: #0a0c10; overflow: hidden; user-select: none; }
  .db-compare[hidden] { display: none; }
  .db-compare img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: contain; }
  .db-after { clip-path: inset(0 0 0 50%); }
  .db-line { position: absolute; top: 0; bottom: 0; left: 50%; width: 2px; margin-left: -1px; background: #fff; box-shadow: 0 0 4px rgba(0,0,0,0.9); pointer-events: none; }
  .db-tag { position: absolute; top: 10px; background: rgba(0,0,0,0.75); color: #fff; font-size: 12px; padding: 3px 9px; border-radius: 10px; }
  .db-tag.l { left: 10px; }
  .db-tag.r { right: 10px; }
  .db-slider { position: absolute; left: 20px; right: 20px; bottom: 12px; width: calc(100% - 40px); margin: 0; accent-color: #fff; }
  .db-bar { padding: 10px 14px 12px; border-top: 1px solid var(--line); display: flex; flex-direction: column; gap: 8px; }
  .db-status { font-size: 13px; min-height: 18px; }
  .db-status.err { color: var(--err-text); }
  .db-status.done { color: var(--ok); font-weight: 600; font-size: 14px; }
  .db-bar progress { width: 100%; height: 8px; }
  .db-row { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
  .db-row .spacer { flex: 1; }
  .db-which { display: inline-flex; border: 1px solid var(--line); border-radius: 8px; overflow: hidden; }
  .db-which[hidden] { display: none; }
  .db-which button { border: none; border-radius: 0; background: transparent; }
  .db-which button[aria-pressed="true"] { background: var(--primary-bg); color: #fff; }
  .db-row button[hidden] { display: none; }
  /* "Replace the original", everywhere: the first click turns the button red ("Confirm: replace
     the original"), the second, within 8 seconds, replaces. (White on --err-bg is 5.6:1.) */
  button.confirm-armed, .enh-panel button.confirm-armed { background: var(--err-bg); border-color: #f87171; color: #fff; }
  button.confirm-armed:hover, .enh-panel button.confirm-armed:hover { background: #a82020; }
  /* Queue, and Clean up's batch window */
  dialog.queue, dialog.batch { padding: 0; border: 1px solid var(--line); border-radius: 12px; background: var(--panel); color: var(--text); }
  dialog.queue { width: min(900px, 96vw); max-height: 90vh; }
  dialog.queue[open] { display: flex; flex-direction: column; }
  dialog.queue::backdrop, dialog.batch::backdrop { background: rgba(0,0,0,0.6); }
  .q-head { display: flex; align-items: center; gap: 12px; padding: 10px 14px; border-bottom: 1px solid var(--line); }
  .q-head h2 { margin: 0; font-size: 16px; }
  .q-sub { flex: 1; color: var(--mute); font-size: 13px; }
  .q-body { overflow-y: auto; padding: 4px 16px 16px; }
  .q-sec h3 { font-size: 14px; margin: 14px 0 6px; }
  .q-sec[hidden] { display: none; }
  .q-line { font-size: 13px; margin: 4px 0; }
  .q-mute { color: var(--mute); }
  .q-sec progress { width: 100%; height: 8px; }
  .q-sec progress[hidden] { display: none; }
  .q-actions { margin: 6px 0 8px; }
  .q-actions button[hidden] { display: none; }
  .q-list { display: flex; flex-direction: column; gap: 3px; }
  .q-h { display: flex; align-items: center; gap: 10px; }
  .q-h button { margin-left: auto; font-size: 12px; font-weight: normal; padding: 2px 10px; }
  .q-h button[hidden] { display: none; }
  .q-row { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 3fr) auto auto; gap: 10px; align-items: center; padding: 5px 8px; border-radius: 6px; background: var(--panel2); font-size: 13px; }
  .q-row .q-name, .q-row .q-what { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .q-row .q-what { color: var(--mute); }
  .q-row.err .q-what { color: var(--err-text); }
  .q-row button { font-size: 12px; padding: 3px 10px; }
  .q-row button.q-x { padding: 3px 8px; }
  .q-badge { display: inline-block; min-width: 18px; margin-left: 6px; padding: 0 5px; border-radius: 9px; background: var(--primary-bg); color: #fff; font-size: 11px; line-height: 18px; text-align: center; }
  .q-badge[hidden] { display: none; }
  dialog.batch { width: min(560px, 94vw); padding: 16px 18px; }
  dialog.batch h2 { margin: 0 0 8px; font-size: 16px; }
  dialog.batch p { font-size: 13px; margin: 8px 0; }
  .b-opt { display: flex; gap: 8px; align-items: baseline; margin: 8px 0; font-size: 14px; }
  .b-all { padding-bottom: 8px; border-bottom: 1px solid var(--line); }
  /* Share (a batch-style window). Text is the batch window's: --text and --mute on --panel. */
  .sh-thumbs { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin: 4px 0 10px; }
  .sh-thumbs img { width: 64px; height: 64px; object-fit: cover; border-radius: 4px; background: #0a0c10; }
  .sh-thumbs span { color: var(--mute); font-size: 13px; }
  dialog.share .b-opt { align-items: center; }
  dialog.share select { width: auto; max-width: 100%; background: var(--panel2); color: var(--text); border: 1px solid var(--line); border-radius: 6px; padding: 5px 8px; font-size: 13px; }
  dialog.share .b-row button[hidden] { display: none; }
  /* Disabled buttons stay readable (--mute on --panel2), as in Clean up. */
  dialog.batch button:disabled { opacity: 1; color: var(--mute); background: var(--panel2); border-color: var(--line); }
  /* Batch review: every photo of a batch with its versions */
  dialog.review { width: min(1240px, 97vw); height: min(880px, 95vh); max-height: none; }
  dialog.review .q-body { flex: 1; min-height: 0; }
  .rv-row { padding: 10px 0; border-bottom: 1px solid var(--line); }
  .rv-head { display: flex; align-items: center; gap: 10px; margin-bottom: 6px; font-size: 13px; }
  .rv-head .rv-name { font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .rv-head button { font-size: 12px; padding: 3px 10px; }
  .rv-done { font-size: 13px; color: var(--ok); font-weight: 600; }
  .rv-thumbs { display: flex; gap: 8px; overflow-x: auto; }
  .rv-pick { flex: none; display: flex; flex-direction: column; align-items: center; gap: 4px; width: 190px; padding: 6px; border: 2px solid var(--line); border-radius: 8px; background: var(--panel2); color: var(--text); cursor: pointer; }
  .rv-pick img { width: 176px; height: 132px; object-fit: contain; background: #000; border-radius: 4px; }
  .rv-pick span { font-size: 12px; line-height: 1.3; text-align: center; }
  .rv-pick[aria-pressed="true"] { border-color: var(--accent); background: #24324d; }
  /* Never faded (the global button:disabled is half opacity): a photo must be seen clearly. */
  .rv-pick:disabled { cursor: default; opacity: 1; }
  .rv-only { display: flex; align-items: center; gap: 6px; font-size: 13px; }
  .rv-only[hidden] { display: none; }
  .rv-missing { display: flex; align-items: center; justify-content: center; width: 176px; height: 132px; border-radius: 4px; background: #000; color: var(--mute); font-size: 12px; }
  .rv-foot { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 10px 14px; border-top: 1px solid var(--line); font-size: 13px; }
  .rv-foot .spacer { flex: 1; }
  .b-status { min-height: 18px; font-size: 13px; color: var(--err-text); }
  .b-row { display: flex; justify-content: flex-end; gap: 10px; margin-top: 10px; }
  .db-hint { font-size: 12px; color: var(--mute); }
  .cu-name { color: var(--text); word-break: break-all; }
  .cu-path { word-break: break-all; }
  .cu-empty { text-align: center; color: var(--mute); padding: 50px 20px; font-size: 14px; }
  /* People (faces found on this PC): Clean up's window. Text is --text / --mute on --bg and
     --panel, as there; names over face pictures are white on black 85%. */
  .pe-intro { max-width: 760px; font-size: 14px; line-height: 1.55; }
  .pe-hint { color: var(--mute); font-size: 13px; margin: 0 0 12px; }
  .pe-group { border: 1px solid var(--line); border-radius: 10px; background: var(--panel); padding: 10px 12px; margin-bottom: 12px; }
  .pe-faces { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
  .pe-face { position: relative; width: 88px; height: 88px; margin: 0; border-radius: 8px; overflow: hidden; cursor: pointer; border: 2px solid transparent; background: #0a0c10; flex: none; }
  .pe-face img { width: 100%; height: 100%; object-fit: cover; display: block; }
  .pe-face input { position: absolute; top: 4px; left: 4px; width: 18px; height: 18px; margin: 0; accent-color: var(--accent); }
  .pe-face:has(input:checked) { border-color: var(--accent); }
  .pe-face:has(input:not(:checked)) img { opacity: 0.45; }
  .pe-face:focus-within { outline: 2px solid var(--accent); outline-offset: 1px; }
  /* A person's confirmed faces: a tick marks one to take off them, so unticked ones are not dimmed. */
  #peConf .pe-face:has(input:not(:checked)) img { opacity: 1; }
  #peConf .pe-face:has(input:not(:checked)) { border-color: transparent; }
  #peConf .pe-face:has(input:checked) { border-color: var(--err-text); }
  #peConf .pe-face:has(input:checked) img { opacity: 0.6; }
  .pe-face .pe-open { position: absolute; right: 3px; bottom: 3px; padding: 0 6px; font-size: 12px; line-height: 18px; border-radius: 6px; background: rgba(0,0,0,0.85); color: #fff; border: none; }
  .pe-more { color: var(--mute); font-size: 13px; padding: 0 6px; }
  .pe-row { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-top: 10px; font-size: 13px; }
  .pe-row label { margin: 0; color: var(--text); }
  .pe-row input[type=text], .pe-head input[type=text] { width: 220px; background: var(--panel2); color: var(--text); border: 1px solid var(--line); border-radius: 6px; padding: 6px 8px; font-size: 13px; }
  .pe-n { color: var(--mute); font-size: 13px; }
  .pe-err { color: var(--err-text); font-size: 13px; }
  .pe-people { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 12px; }
  .pe-card { display: flex; flex-direction: column; align-items: center; gap: 6px; padding: 12px 8px; border: 1px solid var(--line); border-radius: 10px; background: var(--panel); color: var(--text); }
  .pe-card img, .pe-noface { width: 110px; height: 110px; border-radius: 50%; object-fit: cover; background: var(--panel2); display: block; }
  .pe-card .pe-name { font-weight: 600; font-size: 14px; text-align: center; word-break: break-word; }
  .pe-head { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-bottom: 6px; }
  .pe-head img { width: 64px; height: 64px; border-radius: 50%; object-fit: cover; }
  .pe-head h3 { margin: 0; font-size: 18px; }
  .pe-sec { margin: 18px 0 8px; font-size: 15px; }
  dialog.people button.danger { background: var(--err-bg); border-color: var(--err-bg); color: #fff; }
  /* The photo view's faces: a box round each, the name under it (white on black 85%). */
  dialog.lightbox .lb-faces-btn { background: rgba(0,0,0,0.75); color: #fff; border: none; border-radius: 20px; padding: 8px 14px; cursor: pointer; font-size: 13px; }
  dialog.lightbox .lb-faces-btn:hover { background: rgba(0,0,0,0.92); }
  dialog.lightbox .lb-faces-btn[aria-pressed="true"] { background: #1b2a45; box-shadow: inset 0 0 0 2px #9dbcff; }
  dialog.lightbox .lb-faces-btn:focus-visible { outline: 2px solid #9dbcff; outline-offset: 2px; }
  dialog.lightbox .lb-face-layer { position: absolute; pointer-events: none; }
  dialog.lightbox .lb-face-layer[hidden] { display: none; }
  dialog.lightbox .lb-face { position: absolute; padding: 0; background: transparent; border: 2px solid #ffd54f; border-radius: 6px; box-shadow: 0 0 0 1px rgba(0,0,0,0.7); cursor: pointer; pointer-events: auto; }
  dialog.lightbox .lb-face.named { border-color: #7ee787; }
  dialog.lightbox .lb-face.ignored { border-style: dashed; border-color: #b3bbc8; }
  dialog.lightbox .lb-face:focus-visible { outline: 2px solid #9dbcff; outline-offset: 2px; }
  dialog.lightbox .lb-face span { position: absolute; left: 50%; top: 100%; transform: translate(-50%, 4px); white-space: nowrap; background: rgba(0,0,0,0.85); color: #fff; font-size: 12px; padding: 2px 6px; border-radius: 4px; }
  dialog.lightbox .lb-face-none { position: absolute; left: 50%; top: 12px; transform: translateX(-50%); background: rgba(0,0,0,0.85); color: #fff; font-size: 13px; padding: 6px 10px; border-radius: 6px; white-space: nowrap; }
  dialog.lightbox .lb-face-pop { position: absolute; z-index: 6; display: flex; gap: 10px; align-items: flex-start; width: 340px; background: var(--panel); color: var(--text); border: 1px solid var(--line); border-radius: 10px; padding: 10px 12px; box-shadow: 0 8px 24px rgba(0,0,0,0.5); }
  dialog.lightbox .lb-face-pop img { width: 72px; height: 72px; border-radius: 8px; object-fit: cover; flex: none; }
  dialog.lightbox .lb-face-pop label { display: block; font-size: 13px; margin: 0 0 4px; color: var(--text); }
  dialog.lightbox .lb-face-pop input[type=text] { width: 100%; background: var(--panel2); color: var(--text); border: 1px solid var(--line); border-radius: 6px; padding: 6px 8px; font-size: 13px; }
  dialog.lightbox .lb-face-pop .pe-row { margin-top: 8px; }
  dialog.lightbox .lb-face-pop button { padding: 5px 10px; font-size: 12px; }
  dialog.lightbox .lb-face-who { margin-top: 6px; font-size: 12px; color: var(--mute); display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
  .cu-pager { display: flex; align-items: center; justify-content: center; gap: 12px; padding: 8px 18px; border-top: 1px solid var(--line); background: var(--panel); font-size: 13px; }
  .cu-pager[hidden] { display: none; }
  .cu-foot { display: flex; align-items: center; gap: 10px; padding: 8px 18px; border-top: 1px solid var(--line); background: var(--panel); font-size: 12px; color: var(--mute); }
  .cu-foot .spacer { flex: 1; }
  dialog.lightbox.from-cleanup .lb-del-btn { display: none; }
  /* ---- end Clean up ---- */
  /* ---- Find photos on this PC (consolidate). WCAG AA: --text on --panel/--panel2 > 11:1,
     --mute > 6:1, --cs-amber #f5b54a on #21262f 8.5:1 and on #181c24 9.3:1, --ok on #181c24 9.8:1.
     Disabled buttons in this dialog keep full opacity (--mute on --panel2, 6:1). ---- */
  :root { --cs-amber: #f5b54a; }
  dialog.consol { background: var(--panel); color: var(--text); border: 1px solid var(--line); border-radius: 12px; padding: 0; width: 96%; max-width: 1100px; max-height: 92vh; }
  dialog.consol[open] { display: flex; flex-direction: column; }
  dialog.consol [hidden] { display: none !important; }   /* .dlg-foot's display:flex would beat [hidden] */
  dialog.consol::backdrop { background: rgba(0,0,0,0.6); }
  dialog.consol .dlg-body { overflow-y: auto; flex: 1 1 auto; min-height: 0; }
  dialog.consol button:disabled { opacity: 1; color: var(--mute); background: var(--panel2); border-color: var(--line); }
  dialog.consol h3 { font-size: 14px; margin: 0 0 8px; }
  .cs-lead { margin: 0 0 10px; }
  .cs-facts { margin: 0 0 14px 18px; padding: 0; color: var(--mute); font-size: 13px; }
  .cs-facts li { margin: 3px 0; }
  .cs-check { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--text); margin: 12px 0; }
  .cs-check input { width: 16px; height: 16px; accent-color: var(--accent); }
  .cs-actions { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 14px; }
  .cs-info { color: var(--mute); font-size: 13px; margin-top: 10px; }
  .cs-runs { margin-top: 22px; }
  .cs-runs:not(:empty) { border-top: 1px solid var(--line); padding-top: 14px; }
  .cs-run { display: flex; gap: 8px; align-items: center; padding: 6px 0; font-size: 13px; border-bottom: 1px solid var(--line); }
  .cs-run-text { flex: 1; min-width: 0; word-break: break-word; }
  .cs-run button { padding: 4px 10px; font-size: 12px; }
  .cs-bar { height: 8px; background: var(--panel2); border-radius: 4px; overflow: hidden; margin: 10px 0; }
  .cs-bar span { display: block; height: 100%; width: 0; background: var(--accent); transition: width 0.2s; }
  .cs-sub { color: var(--mute); font-size: 12px; word-break: break-all; margin-bottom: 12px; }
  .cs-toolbar { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin: 4px 0 12px; font-size: 13px; }
  .cs-toolbar label { margin: 0; font-size: 13px; color: var(--text); }
  .cs-toolbar select { width: auto; }
  .cg { border: 1px solid var(--line); border-radius: 8px; background: var(--panel2); padding: 8px 10px; margin-bottom: 8px; }
  .cg-row { display: flex; gap: 10px; align-items: center; }
  .cg-row input { width: 18px; height: 18px; accent-color: var(--accent); flex: none; margin: 0; }
  .cg-name { flex: 1; min-width: 0; margin: 0; font-size: 13px; color: var(--text); word-break: break-word; cursor: pointer; }
  .cg-root { font-weight: 600; }
  .cg-count { color: var(--mute); font-size: 12px; white-space: nowrap; }
  .cg-row button { padding: 4px 10px; font-size: 12px; flex: none; }
  .cg-meta { display: flex; flex-wrap: wrap; gap: 6px 10px; align-items: center; margin: 6px 0 0 28px; font-size: 12px; }
  .chip { border: 1px solid var(--line); border-radius: 999px; padding: 1px 8px; color: var(--text); background: var(--panel); }
  .cg-reason { color: var(--cs-amber); }
  .cg-note { color: var(--mute); }
  .cg-thumbs { display: flex; gap: 6px; margin: 8px 0 0 28px; }
  .cg-thumbs img { width: 56px; height: 56px; object-fit: cover; border-radius: 4px; background: #0a0c10; }
  .cg-files { margin: 8px 0 0 28px; border-top: 1px solid var(--line); padding-top: 6px; max-height: 320px; overflow-y: auto; }
  .cf { display: flex; flex-wrap: wrap; gap: 4px 8px; align-items: center; margin: 0; padding: 3px 0; font-size: 12px; color: var(--text); cursor: pointer; }
  .cf input { width: 16px; height: 16px; accent-color: var(--accent); flex: none; margin: 0; }
  .cf-name { min-width: 0; word-break: break-all; }
  .cf-info { color: var(--mute); }
  .badge { border: 1px solid var(--line); border-radius: 4px; padding: 0 5px; font-size: 11px; color: var(--mute); white-space: nowrap; }
  .badge.warn { color: var(--cs-amber); border-color: #6b5320; }
  .cs-skipped { margin-top: 14px; font-size: 13px; }
  .cs-skipped summary { cursor: pointer; color: var(--text); padding: 4px 0; }
  .cs-skip-reason { margin: 10px 0 2px; font-weight: 600; }
  .cs-skip-path { color: var(--mute); font-size: 12px; word-break: break-all; margin-left: 12px; }
  .cs-foot { flex-wrap: wrap; align-items: center; }
  .cs-foot label { margin: 0; font-size: 13px; color: var(--text); }
  .cs-foot input[type=text] { flex: 1 1 320px; width: auto; }
  .cs-foot .hint { flex-basis: 100%; margin: 0; }
  .cs-list { margin: 6px 0 12px 18px; padding: 0; font-size: 12px; }
  .cs-list li { margin: 3px 0; word-break: break-all; }
  .cs-ok { color: var(--ok); }
  .cs-err { color: var(--err-text); }
</style>
</head>
<body>
<div class="auth-banner" id="setupBanner" role="status">
  <span>⚙ <strong>Choose how Photo Finder describes your photos.</strong> <span id="setupText">Pick Anthropic Claude, another AI service, or a local model on this PC.</span></span>
  <button class="reauth" id="setupBtn" type="button">Open Settings</button>
</div>
<div class="update-banner" id="updateBanner" role="status">
  <span id="updateText"></span>
  <button class="upd" id="updateBtn" type="button">Install update</button>
  <button class="close" id="updateDismiss" type="button" aria-label="Dismiss" title="Hide until next time">×</button>
</div>
<header>
  <h1>Photo Finder<span class="version-tag">v<?= htmlspecialchars(PF_VERSION) ?></span></h1>
  <div class="search">
    <input id="q" type="text" placeholder="Search your photos and videos — e.g. dog at beach, blue car, christmas tree, birthday cake">
    <button class="primary" id="searchBtn">Search</button>
  </div>
  <span class="pill" id="pill-total">Total <span class="num">–</span></span>
  <span class="pill clickable" id="pill-videos" role="button" tabindex="0" title="Show only your videos" hidden>▶ Videos <span class="num">–</span></span>
  <span class="pill ok" id="pill-indexed">Indexed <span class="num">–</span></span>
  <span class="pill warn clickable" id="pill-pending" title="Click to review photos waiting to be indexed">Pending <span class="num">–</span></span>
  <span class="pill err clickable" id="pill-errors" title="Click to review, retry or acknowledge errors">Errors <span class="num">–</span></span>
  <span class="pill clickable" id="pill-exported" title="Photos with description+tags embedded into the file metadata — click to review embed errors">Embedded <span class="num">–</span></span>
  <span class="pill" id="pill-geo" title="Photos with GPS coordinates extracted from EXIF">📍 <span class="num">–</span></span>
  <span class="indexbar" id="indexbar" style="display:none">
    <progress id="prog" value="0" max="100"></progress>
    <span id="progtxt"></span>
  </span>
  <span class="pill" id="pill-worker" title="Background worker process running in your user context">Worker <span class="num">–</span></span>
  <button id="scanBtn">Scan folders</button>
  <button id="indexBtn" class="primary">Start indexing</button>
  <button id="exportBtn" title="Write descriptions and tags into the photo files themselves (XMP/IPTC) so Windows, Bridge, Lightroom etc. can see them">Embed metadata</button>
  <button id="consolidateBtn" type="button" title="Search this PC for photos that are not in your library yet, and gather them into it">Find photos on this PC</button>
  <button id="stopBtn" style="display:none">Stop</button>
  <button id="cleanupBtn" title="Find blurry, badly exposed and duplicate photos and move them to the Recycle Bin">Clean up</button>
  <button id="peopleBtn" type="button" title="Find the faces in your photos and name the people in them (on this PC)">People</button>
  <button id="queueBtn" type="button" title="What Fix blur, Enlarge and batches are doing">Queue<span class="q-badge" id="queueBadge" hidden></span></button>
  <button id="logBtn" title="Show live worker log">Log</button>
  <button id="settingsBtn">Settings</button>
</header>

<div id="selbar" class="selbar">
  <span class="sel-count" id="selCount">0 selected</span>
  <button type="button" id="selAllBtn">Select all</button>
  <button type="button" id="selInvertBtn">Invert selection</button>
  <button type="button" id="selClearBtn">Select none</button>
  <button type="button" id="selShareBtn" title="Share the selected photos: Facebook, a text message, email, nearby devices and other apps, or download them">Share selected…</button>
  <button type="button" id="selFixBtn" title="Fix the selected photos one after another on this PC; each gets a copy next to it">Fix selected…</button>
  <span class="sel-spacer"></span>
  <button type="button" id="selDeleteBtn" class="danger">Delete selected</button>
</div>

<main>
  <div class="viewbar" id="viewbar">
    <label for="recentSel">Show</label>
    <span class="media-switch" id="mediaSwitch" role="group" aria-label="Photos or videos">
      <button type="button" data-media="" aria-pressed="true" title="Show photos and videos">Photos and videos</button>
      <button type="button" data-media="photo" aria-pressed="false" title="Show only photos">Photos</button>
      <button type="button" data-media="video" aria-pressed="false" title="Show only videos">▶ Videos</button>
    </span>
    <span class="media-switch" id="detailsSwitch" role="group" aria-label="Descriptions and photo details under each photo">
      <button type="button" data-details="1" aria-pressed="true" title="Show each photo's description and details under it">Details on</button>
      <button type="button" data-details="0" aria-pressed="false" title="Show the photos only">Off</button>
    </span>
    <select id="recentSel" title="Only what Photo Finder recently added, described, edited, rotated, flipped or replaced with a fix">
      <option value="0">All</option>
      <option value="1">Updated in the last day</option>
      <option value="7">Updated in the last 7 days</option>
      <option value="30">Updated in the last 30 days</option>
      <option value="fixed">Fixed photos, with their originals</option>
      <option value="fixed:blur">Fixed: blur removed</option>
      <option value="fixed:colour">Fixed: colour or light adjusted</option>
      <option value="fixed:enlarge">Fixed: enlarged</option>
      <option value="fixed:cloud">Fixed: redrawn by cloud AI</option>
      <option value="fixed:smaller">Fixed: now smaller than the original</option>
    </select>
    <span class="viewbar-gap"></span>
    <label for="sortSel">Order</label>
    <select id="sortSel">
      <option value="new">Newest first</option>
      <option value="old">Oldest first</option>
      <option value="updated">Recently updated first</option>
      <option value="relevance">Best match (when searching)</option>
    </select>
    <span class="viewbar-gap"></span>
    <label for="groupSel">Group by</label>
    <select id="groupSel">
      <option value="month">Month</option>
      <option value="day">Day</option>
      <option value="event">Event (photos taken close together)</option>
      <option value="year">Year</option>
      <option value="folder">Folder</option>
      <option value="none">No grouping</option>
    </select>
    <button type="button" id="slideBtn" class="viewbar-btn" title="Play the photos shown here (or the selected ones) as a slideshow">▶ Slideshow</button>
    <span class="viewbar-count" id="viewCount" aria-live="polite"></span>
    <span class="viewbar-sel" role="group" aria-label="Select">
      <span>Select</span>
      <button type="button" id="viewSelAllBtn" class="viewbar-btn" aria-label="Select all" title="Select every photo shown here, all pages: then Fix selected (colour correction, blur, enlarging), Share or Delete. Each group heading has its own tick box.">All</button>
      <button type="button" id="viewSelInvertBtn" class="viewbar-btn" aria-label="Invert selection" title="Select the photos shown here that are not selected, and unselect the ones that are">Invert</button>
      <button type="button" id="viewSelNoneBtn" class="viewbar-btn" aria-label="Select none" title="Unselect every photo" disabled>None</button>
    </span>
  </div>
  <div id="results" class="grid"></div>
  <div id="empty" class="empty" style="display:none"></div>
  <div class="more-wrap" id="moreWrap" style="display:none"><button type="button" id="moreBtn" class="more-btn">Show more photos</button></div>
</main>

<dialog id="settingsDlg" class="settings" aria-labelledby="settingsTitle">
  <form id="settingsForm" method="dialog">
    <div class="dlg-head">
      <h2 id="settingsTitle">Settings</h2>
      <button type="button" id="closeSettings" aria-label="Close without saving">×</button>
    </div>
    <div class="set-tabs" role="tablist" aria-label="Settings sections">
      <button type="button" role="tab" id="setTab-folders" aria-controls="setPane-folders" aria-selected="true">Photo folders</button>
      <button type="button" role="tab" id="setTab-describe" aria-controls="setPane-describe" aria-selected="false" tabindex="-1">How photos are described</button>
      <button type="button" role="tab" id="setTab-pets" aria-controls="setPane-pets" aria-selected="false" tabindex="-1">Pets</button>
      <button type="button" role="tab" id="setTab-embed" aria-controls="setPane-embed" aria-selected="false" tabindex="-1">Embed metadata</button>
      <button type="button" role="tab" id="setTab-updates" aria-controls="setPane-updates" aria-selected="false" tabindex="-1">Updates</button>
      <button type="button" role="tab" id="setTab-fixblur" aria-controls="setPane-fixblur" aria-selected="false" tabindex="-1">Fix blur</button>
      <button type="button" role="tab" id="setTab-advanced" aria-controls="setPane-advanced" aria-selected="false" tabindex="-1">Advanced</button>
    </div>
    <div class="dlg-body">

      <div class="set-pane" role="tabpanel" id="setPane-folders" aria-labelledby="setTab-folders">
        <label for="photoDirs" class="first">Photo folders (one per line)</label>
        <textarea id="photoDirs" placeholder="C:\Users\YourName\Pictures&#10;D:\Backups\Photos"></textarea>
        <div class="hint">Subfolders are included. Backslashes or forward slashes both work.</div>
        <label class="set-check spaced"><input id="watchFolders" type="checkbox"> Add new photos automatically</label>
        <div class="hint">Photo Finder checks these folders every minute and describes new photos as they arrive, for example from your phone's camera roll in OneDrive. When more than 500 are waiting (a big folder just added), they wait for Start indexing. Turn it off to add photos only with Scan folders.</div>
        <label class="set-check spaced"><input id="videosOn" type="checkbox"> Include videos</label>
        <div class="hint" id="videoHint">Videos in these folders are described from four of their frames, about what a photo costs, and play in the photo view. The first one downloads FFmpeg, a free video tool (about <?= (int)round(Video::FFMPEG['bytes'] / 1048576) ?> MB, once). Videos a browser cannot play as they are (.avi, .wmv, some phone videos) get a playback copy; the original is never changed.</div>
        <div class="hint" id="videoStatus"></div>
        <button type="button" id="consolFromSettings" class="set-inline-btn">Find photos elsewhere on this PC…</button>

        <label for="excludedDirs">Folder names to skip (one per line)</label>
        <textarea id="excludedDirs" placeholder="Screenshots&#10;Thumbnails"></textarea>
        <div class="hint">Folder names, not paths, skipped at any depth when scanning and searching. Default: Screenshots.</div>
        <div class="set-row">
          <button type="button" id="purgeExcludedBtn">Remove indexed photos from these folders</button>
          <button type="button" id="purgeMissingBtn">Remove entries for files no longer on disk</button>
        </div>
      </div>

      <div class="set-pane" role="tabpanel" id="setPane-describe" aria-labelledby="setTab-describe" hidden>
        <div class="hint first">An AI model writes each photo's description and search tags. The free option runs it on this PC, so your photos never leave it; the cloud options send each photo to that service.</div>
        <label for="backend">AI provider</label>
        <select id="backend">
          <option value="local">Free – on this PC (local model; your photos never leave this PC)</option>
          <option value="anthropic">Anthropic Claude (cloud, paid per photo, your API key)</option>
          <option value="openai">Another AI service (cloud, OpenAI-compatible, your API key)</option>
        </select>

        <div class="provider-panel" data-provider="anthropic">
          <label for="apiKey">Anthropic API key</label>
          <input id="apiKey" type="password" autocomplete="off" placeholder="sk-ant-...">
          <div class="hint">Create a key at console.anthropic.com. Leave blank to keep the saved key.</div>
          <label for="model">Model</label>
          <select id="model"></select>
          <div class="provider-note">
            <strong>Cost:</strong> billed by Anthropic to your own account. With Claude Haiku 5.5 at the default image size, roughly $3–5 per 10,000 photos (an estimate). Sonnet costs about 20 times as much, Opus about 40 times. Current prices: anthropic.com/pricing.<br>
            <strong>Privacy:</strong> each photo you index is sent to Anthropic, and Anthropic's privacy policy applies.
          </div>
        </div>

        <div class="provider-panel" data-provider="openai">
          <label for="openaiUrl">Service address (API base URL)</label>
          <input id="openaiUrl" type="text" list="openaiUrlPresets" placeholder="https://api.openai.com/v1">
          <datalist id="openaiUrlPresets">
            <option value="https://api.openai.com/v1">OpenAI</option>
            <option value="https://generativelanguage.googleapis.com/v1beta/openai">Google Gemini</option>
            <option value="https://openrouter.ai/api/v1">OpenRouter</option>
          </datalist>
          <label for="openaiKey">API key</label>
          <input id="openaiKey" type="password" autocomplete="off">
          <label for="openaiModel">Model (must accept images)</label>
          <div class="set-row nowrap">
            <input id="openaiModel" type="text" list="openaiModels" style="flex:1">
            <button type="button" id="openaiListBtn">List models</button>
          </div>
          <datalist id="openaiModels"></datalist>
          <div class="provider-note">
            <strong>Cost:</strong> billed by that service to your own account; it depends on the service and model.<br>
            <strong>Privacy:</strong> each photo you index is sent to that service, and its privacy policy applies.
          </div>
        </div>

        <div class="provider-panel" data-provider="local">
          <div class="local-check" id="localCheck" aria-live="polite">
            <div class="lc-row"><span class="lc-label">This PC</span><span id="lcPc">Checking…</span></div>
            <div class="lc-row"><span class="lc-label">Ollama</span><span id="lcOllama">Checking…</span>
              <button type="button" id="lcGetOllama" style="display:none">Get Ollama (free)</button></div>
            <div class="lc-row"><span class="lc-label">Model</span><span id="lcModel">Checking…</span>
              <button type="button" id="lcPull" style="display:none"></button></div>
            <progress id="lcProg" max="100" value="0" style="display:none"></progress>
            <div class="lc-row lc-last"><span class="lc-verdict" id="lcVerdict"></span>
              <button type="button" id="lcRecheck">Check again</button></div>
          </div>
          <label for="localModel">Model</label>
          <div class="set-row nowrap">
            <input id="localModel" type="text" list="localModels" style="flex:1">
            <button type="button" id="localListBtn">Find models</button>
          </div>
          <datalist id="localModels"></datalist>
          <details class="set-more">
            <summary>What to expect from a model on this PC</summary>
            <div class="provider-note warn">
              <ul>
                <li><strong>Software:</strong> Ollama (ollama.com) or LM Studio (lmstudio.ai), both free, with a vision model (one that reads pictures).</li>
                <li><strong>Graphics card:</strong> 8 GB or more of video memory is recommended. Without one, the model runs on the processor and can take a minute or more per photo.</li>
                <li><strong>Time:</strong> roughly 3–10 seconds per photo on a good graphics card, so 10,000 photos take about 8–30 hours; without one, several days.</li>
                <li><strong>Disk and memory:</strong> a vision model is typically a 2–10 GB download and needs about that much free memory while it runs.</li>
                <li><strong>Quality:</strong> descriptions are usually less detailed than the cloud options, and reading text in photos is weaker.</li>
                <li><strong>Cost:</strong> nothing per photo, just your PC's electricity while it indexes.</li>
              </ul>
              These figures are rough; they depend on your hardware and the model.
            </div>
          </details>
          <details class="set-more">
            <summary>Local server address</summary>
            <input id="localUrl" type="text" list="localUrlPresets" aria-label="Local server address">
            <datalist id="localUrlPresets">
              <option value="http://localhost:11434/v1">Ollama</option>
              <option value="http://localhost:1234/v1">LM Studio</option>
            </datalist>
            <div class="hint">Only an address on this PC is accepted. Ollama: http://localhost:11434/v1 · LM Studio: http://localhost:1234/v1</div>
          </details>
        </div>

        <div class="set-row">
          <button type="button" id="testProviderBtn">Test with a sample picture</button>
          <span class="hint" style="margin:0">Uses the settings above, saved or not. A cloud test costs a fraction of a cent.</span>
        </div>
        <div class="test-result" id="testResult" role="status"></div>

        <div id="reindexBox" style="display:none; margin-top:12px;">
          <div class="hint" id="reindexText" style="margin:0 0 6px;"></div>
          <button type="button" id="reindexBtn">Re-describe them with the current model</button>
        </div>
      </div>

      <div class="set-pane" role="tabpanel" id="setPane-pets" aria-labelledby="setTab-pets" hidden>
        <div class="hint first">The describing AI names your pets when it sees them, so their names are in the descriptions and tags, a search for one finds them, and Embed metadata writes them as keywords. Describe each pet so it can be told from other animals (kind, colour, breed, size, markings), and give the year it joined your family: photos from before then never name it, nor from after the year it left. People's face recognition is for human faces; pets are recognised from these descriptions, and only when the animal clearly matches.</div>
        <div class="pet-head" aria-hidden="true"><span>Name</span><span>What it looks like</span><span>Since (year)</span><span>Until (year)</span><span></span></div>
        <div id="petRows"></div>
        <div class="set-row"><button type="button" id="petAddBtn">Add a pet</button><button type="button" id="petSaveBtn" class="primary">Save pets</button></div>
        <div class="hint" id="petStatus" aria-live="polite"></div>
      </div>

      <div class="set-pane" role="tabpanel" id="setPane-embed" aria-labelledby="setTab-embed" hidden>
        <div class="hint first">Writes descriptions and tags into the photo files themselves (XMP/IPTC/EXIF), so Windows Explorer, Adobe Bridge, Lightroom, Apple Photos and others can search them. The pictures themselves are not changed.</div>
        <label for="exiftoolPath">ExifTool path</label>
        <div class="set-row nowrap">
          <input id="exiftoolPath" type="text" placeholder="auto-detect or paste path to exiftool.exe" style="flex:1">
          <button type="button" id="detectExiftoolBtn">Auto-detect</button>
        </div>
        <div class="hint" id="exiftoolPathHint">Bundled with Photo Finder.</div>
        <div class="set-checks">
          <label><input id="expDescription" type="checkbox"> Embed description (caption)</label>
          <label><input id="expTags" type="checkbox"> Embed tags (keywords)</label>
          <label><input id="expOcrText" type="checkbox"> Also add text found in the photo as keywords</label>
          <label><input id="expReplaceDesc" type="checkbox"> Replace an existing description (tags are always added)</label>
          <label><input id="expOverwriteOrig" type="checkbox"> Change files in place (untick to keep .jpg_original backups)</label>
        </div>
        <label for="expBatchSize">Photos per ExifTool run</label>
        <input id="expBatchSize" type="number" min="1" max="100" class="narrow">
        <div class="hint">25–50 is efficient. Higher is faster, but a failed run affects more photos.</div>
      </div>

      <div class="set-pane" role="tabpanel" id="setPane-updates" aria-labelledby="setTab-updates" hidden>
        <label class="set-check first"><input id="updateAuto" type="checkbox"> Check for updates automatically when Photo Finder opens</label>
        <div class="hint">The check asks GitHub (github.com/tadosborn/photo-finder) whether a newer version has been released; nothing about you or your photos is sent. Updates are verified before they install, and your index, settings and photos are kept.</div>
        <div class="set-row">
          <span id="updateStatus" class="hint" style="flex:1; margin:0;">Version <?= htmlspecialchars(PF_VERSION) ?></span>
          <button type="button" id="checkUpdatesBtn">Check now</button>
        </div>
<?php if (Updater::isInstalled()): ?>
        <label>Bookmark</label>
        <div class="set-row"><a id="pfLink" href="photofinder:open" draggable="true">Photo Finder</a></div>
        <div class="hint">Drag this link to your bookmarks bar. It starts Photo Finder if it is not running and opens it, like the Start menu. (A bookmark of this page itself stops working if Photo Finder has to move to another port, because another program is using its own.) The browser asks the first time whether to open Photo Finder.</div>
<?php endif; ?>
      </div>

      <div class="set-pane" role="tabpanel" id="setPane-fixblur" aria-labelledby="setTab-fixblur" hidden>
        <div class="hint first">Fix blur (in Clean up's Blurry list and in the photo view) makes a sharper version of a blurred photo; Enlarge (in Clean up's Small list and in the photo view) makes a larger one. Every version is saved as a copy in an Originals folder inside the photo's folder and shown beside it; you can then put the best one in the original's place (the original is kept in that Originals folder under its own name; Clean up's "Versions & originals" list deletes them in bulk when you choose). Versions and kept originals stay out of the gallery, so it shows each picture once.</div>
        <label>On this PC (free)</label>
        <div class="set-row">
          <span id="fbLocalState" class="hint" style="flex:1; margin:0;">Checking…</span>
          <button type="button" id="fbSetupBtn" style="display:none">Set up now</button>
        </div>
        <progress id="fbSetupProg" max="100" value="0" style="display:none; width:100%"></progress>
        <div class="hint">An AI model (NAFNet) runs on this PC, so photos never leave it. Best on camera shake and motion blur; it cannot rescue a photo that is out of focus. About 2 minutes per photo.</div>
        <label for="geminiKey">Cloud AI (optional): Google Gemini API key</label>
        <input id="geminiKey" type="password" autocomplete="off">
        <div class="hint">Create a key in Google AI Studio (aistudio.google.com). Leave blank to keep the saved key.</div>
        <label for="geminiModel">Gemini model</label>
        <select id="geminiModel"></select>
        <div class="provider-note">
          <strong>Cost:</strong> <span id="geminiCost">billed by Google to your account</span>, only when you click "Try cloud AI".<br>
          <strong>Privacy and results:</strong> the photo is sent to Google. The AI redraws the photo, so faces and text can come out different; Google marks its results with an invisible SynthID watermark.
        </div>
        <label for="falKey">More cloud AI (optional): fal.ai API key</label>
        <div style="display:flex; gap:8px; align-items:center;">
          <input id="falKey" type="password" autocomplete="off" style="flex:1">
          <button type="button" id="falCheckBtn">Check</button>
        </div>
        <div class="hint" id="falState" role="status" aria-live="polite">Adds SeedVR2 (small and medium photos) and Topaz Recover (large photos) to "Quick" in Fix selected photos. Create a key at fal.ai (API Keys) and add credit there (Billing): it is prepaid. Leave blank to keep the saved key.</div>
        <div class="provider-note">
          <strong>Cost:</strong> SeedVR2 about $0.001 per megapixel (about half a cent a photo); Topaz Recover $0.08 per 4 megapixels (about $0.16 to $0.40 for a large photo), billed by fal.ai to your account, only in Quick batches you start.<br>
          <strong>Privacy and results:</strong> the photo is sent to fal.ai (and, for Topaz Recover, to Topaz Labs). In a test on family photos both kept faces true at those sizes; each result is kept as its own version, and the AI pick checks every face.
        </div>
      </div>

      <div class="set-pane" role="tabpanel" id="setPane-advanced" aria-labelledby="setTab-advanced" hidden>
        <label for="maxDim" class="first">Largest image size sent to the AI (pixels)</label>
        <input id="maxDim" type="number" min="256" max="2000" step="64" class="narrow">
        <div class="hint">Smaller is cheaper and faster. 1024–1568 is plenty for search.</div>
        <label for="batchSize">Photos per indexing step</label>
        <input id="batchSize" type="number" min="1" max="25" class="narrow">
        <div class="hint">How many photos the indexer describes before it checks for Stop or changed settings. 5 is fine.</div>
        <div class="set-danger">
          <div class="hint" style="margin:0 0 8px;">Index tools. These act at once, without Save.</div>
          <div class="set-row">
            <button type="button" id="resetErrorsBtn">Reset errored items</button>
            <button type="button" id="clearAllBtn">Clear index</button>
          </div>
        </div>
      </div>
    </div>
    <div class="dlg-foot">
      <button type="button" id="cancelSettingsBtn">Cancel</button>
      <button type="button" class="primary" id="saveSettingsBtn">Save</button>
    </div>
  </form>
</dialog>

<dialog id="errorsDlg" class="errors">
  <form method="dialog">
    <div class="dlg-head">
      <h2 id="errorsDlgTitle">Errors</h2>
      <button type="button" id="closeErrors">×</button>
    </div>
    <div class="dlg-body">
      <div class="err-tabs">
        <button type="button" data-err-tab="index" class="tab-active">Indexing errors <span id="errIndexCount">0</span></button>
        <button type="button" data-err-tab="pending">Pending <span id="errPendingCount">0</span></button>
        <button type="button" data-err-tab="export">Embed errors <span id="errExportCount">0</span></button>
      </div>
      <div class="err-summary">
        <span id="errSummaryText"></span>
        <label><input type="checkbox" id="errShowAck"> Show acknowledged</label>
      </div>
      <div id="errList"></div>
    </div>
    <div class="dlg-foot">
      <button type="button" id="retryAllErrorsBtn">Retry all visible</button>
      <button type="button" id="ackAllErrorsBtn">Acknowledge all visible</button>
      <button type="button" class="primary" id="closeErrors2">Done</button>
    </div>
  </form>
</dialog>

<dialog id="lightbox" class="lightbox">
  <button class="lb-nav lb-prev" id="lbPrev" title="Previous (←)">‹</button>
  <img id="lbImg" alt="">
  <video id="lbVideo" controls playsinline preload="metadata" hidden></video>
  <div class="lb-face-layer" id="lbFaceLayer" hidden></div>
  <div class="lb-status" id="lbStatus" role="status" aria-live="polite"></div>
  <button class="lb-nav lb-next" id="lbNext" title="Next (→)">›</button>
  <div class="lb-counter" id="lbCounter"></div>
  <div class="lb-tools">
    <button class="lb-enl-btn" id="lbEnlBtn" type="button" title="Make a larger, sharper copy of a small photo with AI">Enlarge</button>
    <button class="lb-rot-btn lb-rot-l" id="lbRotL" type="button" title="Rotate left (Shift+R)" aria-label="Rotate left">⟲</button>
    <button class="lb-rot-btn lb-rot-r" id="lbRotR" type="button" title="Rotate right (R)" aria-label="Rotate right">⟳</button>
    <button class="lb-flip-btn" id="lbFlipBtn" type="button" title="Flip left to right: puts a mirror image (backwards writing) the right way round (M)">⇆ Flip</button>
    <button class="lb-fix-btn" id="lbFixBtn" type="button" title="Make a sharper copy of a blurred photo with AI">Fix blur</button>
    <button class="lb-enh-btn" id="lbEnhBtn" type="button" title="Fix colour, brightness and contrast; sharpen slightly soft photos">✨ Enhance</button>
    <button class="lb-faces-btn" id="lbFacesBtn" type="button" aria-pressed="false" title="Show who is in this photo, and name the faces (F)">👤 Faces</button>
    <button class="lb-faces-btn" id="lbInfoBtn" type="button" aria-pressed="true" title="Show or hide the description and photo details (I)">ℹ Info</button>
    <button class="lb-faces-btn" id="lbSlideBtn" type="button" title="Play a slideshow from this photo (P)">▶ Slideshow</button>
    <button class="lb-faces-btn" id="lbFullBtn" type="button" title="Full screen (Enter)">⛶ Full screen</button>
    <button class="lb-share-btn" id="lbShareBtn" type="button" title="Share this photo: Facebook, a text message, email, nearby devices and other apps, copy or download (S)">Share</button>
    <button class="lb-del-btn" id="lbDelBtn" type="button" title="Move this photo, with its saved versions and kept original, to the Recycle Bin (Del)">🗑 Delete</button>
    <button class="lb-edit-btn" id="lbEditBtn" type="button" title="Edit metadata (E)">✎ Edit</button>
    <button class="lb-close" id="lbClose" type="button" title="Close (Esc)">×</button>
  </div>
  <div class="lb-meta">
    <div class="desc" id="lbDesc"></div>
    <div class="tags" id="lbFaces"></div>
    <div class="tags" id="lbTags"></div>
    <div class="tags" id="lbWhere"></div>
    <div class="tags" id="lbPath"></div>
    <div class="lb-details" id="lbDetails"></div>
    <div class="tags" id="lbKeys" style="margin-top:8px; opacity:0.8;">Arrow keys: navigate · R / Shift+R: rotate · M: flip · I: toggle info · P: slideshow · Enter: full screen · E: edit · F: faces · S: share · Esc: close</div>
  </div>
  <div class="lb-editor" id="lbEditor">
    <h3>Edit metadata <span class="manual-badge" id="lbManualBadge" style="display:none">manually edited — worker won't overwrite</span></h3>
    <label>Description</label>
    <textarea id="editDesc"></textarea>
    <label>Tags (comma separated)</label>
    <input type="text" id="editTags">
    <label>People (comma separated)</label>
    <input type="text" id="editFaces">
    <label>Text in image (OCR)</label>
    <textarea id="editText"></textarea>
    <div class="edit-actions">
      <button type="button" class="reset-btn" id="lbResetManual" title="Discard your edits and have the AI describe this photo again">Reset to AI</button>
      <button type="button" id="lbCancel">Cancel</button>
      <button type="button" class="primary" id="lbSave">Save</button>
    </div>
  </div>
</dialog>

<!-- ---- Slideshow: the photos of the view (or the selected ones), one after another ---- -->
<dialog id="slideDlg" class="slideshow" aria-label="Slideshow" tabindex="-1">
  <div class="ss-stage">
    <div class="ss-layer" id="ssA"><img alt=""></div>
    <div class="ss-layer" id="ssB"><img alt=""></div>
    <video id="ssVideo" playsinline hidden></video>
  </div>
  <div class="ss-caption" id="ssCaption" aria-live="polite"></div>
  <div class="ss-bar" id="ssBar">
    <button type="button" id="ssPrev" title="Previous (←)" aria-label="Previous">‹</button>
    <button type="button" id="ssPlay" title="Pause (Space)" aria-label="Pause">❚❚</button>
    <button type="button" id="ssNext" title="Next (→)" aria-label="Next">›</button>
    <span class="ss-count" id="ssCount"></span>
    <label>Every <select id="ssDelay" title="How long each photo stays"><option value="2">2 s</option><option value="3">3 s</option><option value="5">5 s</option><option value="8">8 s</option><option value="10">10 s</option><option value="15">15 s</option><option value="20">20 s</option><option value="30">30 s</option><option value="60">1 min</option></select></label>
    <label>Transition <select id="ssTrans"><option value="random">Random</option><option value="fade">Fade</option><option value="black">Fade through black</option><option value="kenburns">Ken Burns (slow zoom and pan)</option><option value="slide-left">Slide left</option><option value="slide-right">Slide right</option><option value="slide-up">Slide up</option><option value="slide-down">Slide down</option><option value="cover">Cover</option><option value="wipe">Wipe</option><option value="circle">Circle</option><option value="zoom-in">Zoom in</option><option value="zoom-out">Zoom out</option><option value="blur">Blur</option><option value="flip">Flip</option><option value="none">None</option></select></label>
    <label>Order <select id="ssOrder"><option value="in">As shown</option><option value="shuffle">Shuffle</option></select></label>
    <label class="ss-check" title="Show each photo's description, place and date (C)"><input type="checkbox" id="ssCaptions"> Captions</label>
    <label class="ss-check" title="Play each video to its end in the slideshow; otherwise videos are left out"><input type="checkbox" id="ssVideos"> Videos</label>
    <button type="button" id="ssFull" title="Full screen (F)">⛶ Full screen</button>
    <button type="button" id="ssClose" title="Close (Esc)" aria-label="Close the slideshow">×</button>
  </div>
</dialog>

<!-- ---- Clean up: review screen (lib/Cleanup.php, api.php cleanup_* actions) ---- -->
<dialog id="cleanupDlg" class="cleanup" aria-labelledby="cuTitle">
  <div class="cu-head">
    <h2 id="cuTitle">Clean up</h2>
    <span class="cu-status" id="cuStatus" role="status"></span>
    <button type="button" id="cuAnalyzeBtn" title="Measure sharpness, brightness and duplicates from the thumbnails. Runs on this PC; no AI, no cost.">Analyse library</button>
    <button type="button" class="cu-close" id="cuClose" aria-label="Close clean up" title="Close (Esc)">×</button>
  </div>
  <div class="cu-progress" id="cuProgress" hidden>
    <progress id="cuProg" value="0" max="100"></progress>
    <span id="cuProgTxt" role="status"></span>
    <button type="button" id="cuStopBtn">Stop</button>
  </div>
  <div class="cu-tabs" role="tablist" aria-label="Kinds of problem photos">
    <button type="button" role="tab" id="cuTabBlurry" data-cu-tab="blurry" aria-selected="true" aria-controls="cuBody">Blurry<span class="cu-count" id="cuCountBlurry">–</span></button>
    <button type="button" role="tab" id="cuTabExposure" data-cu-tab="exposure" aria-selected="false" aria-controls="cuBody">Too dark / too bright / blank<span class="cu-count" id="cuCountExposure">–</span></button>
    <button type="button" role="tab" id="cuTabDuplicates" data-cu-tab="duplicates" aria-selected="false" aria-controls="cuBody">Duplicates<span class="cu-count" id="cuCountDuplicates">–</span></button>
    <button type="button" role="tab" id="cuTabSmall" data-cu-tab="small" aria-selected="false" aria-controls="cuBody">Small<span class="cu-count" id="cuCountSmall">–</span></button>
    <button type="button" role="tab" id="cuTabOriginals" data-cu-tab="originals" aria-selected="false" aria-controls="cuBody">Versions &amp; originals<span class="cu-count" id="cuCountOriginals">–</span></button>
  </div>
  <div class="cu-controls" id="cuCtlBlurry">
    <label for="cuBlurRange">Sensitivity</label>
    <span class="hint" aria-hidden="true">only the worst</span>
    <input type="range" id="cuBlurRange" min="10" max="150" step="5" value="40" aria-describedby="cuBlurVal">
    <span class="hint" aria-hidden="true">more</span>
    <span id="cuBlurVal"></span>
    <label><input type="checkbox" id="cuBlurAi" checked> Include photos the AI described as blurry</label>
  </div>
  <div class="cu-controls" id="cuCtlExposure" hidden>
    <span class="hint">Nearly black photos with no highlights, washed-out white ones, and frames with hardly any detail.</span>
  </div>
  <div class="cu-controls" id="cuCtlDuplicates" hidden>
    <label for="cuDupMode">Find</label>
    <select id="cuDupMode">
      <option value="0">Exact copies only</option>
      <option value="4" selected>Copies, including resized ones</option>
      <option value="6">Copies and similar shots (bursts)</option>
    </select>
    <span class="hint">The best copy (most pixels, then largest file, then earliest date) is never selected for you.</span>
  </div>
  <div class="cu-controls" id="cuCtlOriginals" hidden>
    <span class="hint">The versions Fix blur, Enlarge and batches saved, and the originals "Replace the original" kept. They stay out of the gallery so it shows each picture once. Select all and move them to the Recycle Bin when you no longer need them.</span>
    <button type="button" id="cuRestoreAllBtn" hidden title="Put every kept original back in its photo's place; each version that replaced one is kept next to it">Restore every original</button>
  </div>
  <div class="cu-controls" id="cuCtlSmall" hidden>
    <label for="cuSmallSide">Smaller than</label>
    <select id="cuSmallSide">
      <option value="640">640 px (very small)</option>
      <option value="1024">1024 px</option>
      <option value="1600" selected>1600 px</option>
    </select>
    <span class="hint">on the long side, smallest first. "Enlarge…" makes larger, sharper versions, saved next to the original, to compare side by side.</span>
  </div>
  <div class="cu-actions">
    <button type="button" id="cuSelAll">Select all</button>
    <button type="button" id="cuSelNone">Select none</button>
    <button type="button" id="cuSelInvert">Invert selection</button>
    <button type="button" id="cuSelExtra" hidden>Select all extra copies</button>
    <span class="cu-selcount" id="cuSelCount" role="status">0 selected</span>
    <span class="spacer"></span>
    <button type="button" id="cuFixSelBtn" title="Fix the selected photos one after another on this PC; each gets a copy next to it">Fix selected…</button>
    <button type="button" id="cuKeepBtn" title="Hide the selected photos from Clean up for good. Nothing is deleted.">Keep (don't show again)</button>
    <button type="button" id="cuDeleteBtn" class="danger">Move selected to Recycle Bin</button>
    <button type="button" id="cuDeleteCancel" hidden>Cancel</button>
  </div>
  <div class="cu-result" id="cuResult" role="status" hidden></div>
  <div class="cu-body" id="cuBody" role="tabpanel" aria-labelledby="cuTabBlurry"></div>
  <div class="cu-pager" id="cuPager" hidden>
    <button type="button" id="cuPrev">‹ Previous</button>
    <span id="cuPageTxt"></span>
    <button type="button" id="cuNext">Next ›</button>
  </div>
  <div class="cu-foot">
    <span id="cuKeptTxt"></span>
    <span class="spacer"></span>
    <button type="button" id="cuUnkeepBtn" hidden>Show kept photos again</button>
  </div>
</dialog>
<!-- ---- end Clean up ---- -->

<!-- ---- Fix blur and Enlarge (lib/Deblur.php): the original and every result side by side, or a slider ---- -->
<dialog id="deblurDlg" class="deblur" aria-labelledby="dbTitle">
  <div class="db-head">
    <h2 id="dbTitle">Fix blur</h2>
    <span class="db-name" id="dbName"></span>
    <span class="db-viewbar" role="group" aria-label="View">
      <button type="button" id="dbViewGrid" aria-pressed="true" title="Original and every result next to each other">Side by side</button>
      <button type="button" id="dbViewSlider" aria-pressed="false" title="Original and one result on top of each other, with a slider">Slider</button>
    </span>
    <span class="db-viewbar" role="group" aria-label="Zoom (side by side)" id="dbZoomBar">
      <button type="button" data-zoom="1" aria-pressed="true" title="Whole photos">Fit</button>
      <button type="button" data-zoom="2" aria-pressed="false" title="Zoom in; move the mouse over a photo to look around">2×</button>
      <button type="button" data-zoom="4" aria-pressed="false" title="Zoom in further; move the mouse over a photo to look around">4×</button>
    </span>
    <span class="db-viewbar" role="group" aria-label="Flip between the versions" id="dbFlipBar" hidden>
      <button type="button" id="dbFlipPrev" title="Previous version (←)" aria-label="Previous version">‹</button>
      <span class="db-flip-name" id="dbFlipName" aria-live="polite"></span>
      <button type="button" id="dbFlipNext" title="Next version (→)" aria-label="Next version">›</button>
      <button type="button" id="dbFlipAll" title="All versions side by side (Esc, or click the picture)">All</button>
    </span>
    <button type="button" class="db-close" id="dbClose" aria-label="Close Fix blur" title="Close (Esc). Work in progress carries on.">×</button>
  </div>
  <div class="db-grid" id="dbGrid">
    <figure class="db-pane" id="dbPaneOrig">
      <img alt="Original photo">
      <figcaption><span class="db-cap">Original</span></figcaption>
    </figure>
    <figure class="db-pane" id="dbPaneKept" data-kind="kept" hidden>
      <img alt="The original, kept beside the photo">
      <figcaption><span class="db-cap">Original (kept)</span></figcaption>
    </figure>
    <figure class="db-pane" data-kind="local" hidden>
      <img alt="Fixed on this PC" hidden>
      <figcaption><span class="db-cap">On this PC</span><button type="button" class="db-pick" data-kind="local" aria-pressed="false">Use this</button></figcaption>
      <div class="db-pane-note"></div>
    </figure>
    <figure class="db-pane" data-kind="cloud" hidden>
      <img alt="Redrawn by cloud AI" hidden>
      <figcaption><span class="db-cap">Cloud AI (redrawn)</span><button type="button" class="db-pick" data-kind="cloud" aria-pressed="false">Use this</button></figcaption>
      <div class="db-pane-note"></div>
    </figure>
    <figure class="db-pane" data-kind="chain" hidden>
      <img alt="Fixed on this PC, then redrawn by cloud AI" hidden>
      <figcaption><span class="db-cap">On this PC, then cloud AI</span><button type="button" class="db-pick" data-kind="chain" aria-pressed="false">Use this</button></figcaption>
      <div class="db-pane-note"></div>
    </figure>
    <figure class="db-pane" data-kind="up_local" hidden>
      <img alt="Enlarged on this PC" hidden>
      <figcaption><span class="db-cap">Enlarged on this PC</span><button type="button" class="db-pick" data-kind="up_local" aria-pressed="false">Use this</button></figcaption>
      <div class="db-pane-note"></div>
    </figure>
    <figure class="db-pane" data-kind="up_cloud" hidden>
      <img alt="Enlarged by cloud AI" hidden>
      <figcaption><span class="db-cap">Enlarged by cloud AI (redrawn)</span><button type="button" class="db-pick" data-kind="up_cloud" aria-pressed="false">Use this</button></figcaption>
      <div class="db-pane-note"></div>
    </figure>
    <figure class="db-pane" data-kind="seedvr" hidden>
      <img alt="Blur removed by SeedVR2 (fal.ai)" hidden>
      <figcaption><span class="db-cap">SeedVR2 (fal.ai)</span><button type="button" class="db-pick" data-kind="seedvr" aria-pressed="false">Use this</button></figcaption>
      <div class="db-pane-note"></div>
    </figure>
    <figure class="db-pane" data-kind="topaz" hidden>
      <img alt="Blur removed by Topaz Recover (fal.ai)" hidden>
      <figcaption><span class="db-cap">Topaz Recover (fal.ai)</span><button type="button" class="db-pick" data-kind="topaz" aria-pressed="false">Use this</button></figcaption>
      <div class="db-pane-note"></div>
    </figure>
    <figure class="db-pane" data-kind="color" hidden>
      <img alt="Colour corrected in a batch" hidden>
      <figcaption><span class="db-cap">Colour corrected</span><button type="button" class="db-pick" data-kind="color" aria-pressed="false">Use this</button></figcaption>
      <div class="db-pane-note"></div>
    </figure>
    <figure class="db-pane" data-kind="up_local_2x" hidden>
      <img alt="Enlarged 2×, from a batch" hidden>
      <figcaption><span class="db-cap">Enlarged 2×</span><button type="button" class="db-pick" data-kind="up_local_2x" aria-pressed="false">Use this</button></figcaption>
      <div class="db-pane-note"></div>
    </figure>
    <figure class="db-pane" data-kind="fixed" hidden>
      <img alt="All fixes, from a batch" hidden>
      <figcaption><span class="db-cap">All fixes</span><button type="button" class="db-pick" data-kind="fixed" aria-pressed="false">Use this</button></figcaption>
      <div class="db-pane-note"></div>
    </figure>
    <figure class="db-pane" data-kind="fixed_2x" hidden>
      <img alt="All fixes at 2×, from a batch" hidden>
      <figcaption><span class="db-cap">All fixes, 2×</span><button type="button" class="db-pick" data-kind="fixed_2x" aria-pressed="false">Use this</button></figcaption>
      <div class="db-pane-note"></div>
    </figure>
  </div>
  <div class="db-compare" id="dbCompare" hidden>
    <img id="dbBefore" alt="Original photo">
    <img id="dbAfter" class="db-after" alt="Result" hidden>
    <div class="db-line" id="dbLine" hidden></div>
    <span class="db-tag l">Original</span>
    <span class="db-tag r" id="dbTagR" hidden>On this PC</span>
    <input type="range" class="db-slider" id="dbSlider" min="0" max="100" value="50" aria-label="Compare: drag to show more of the original or of the result" hidden>
  </div>
  <div class="db-bar">
    <div class="db-status" id="dbStatus" role="status" aria-live="polite"></div>
    <progress id="dbProg" max="100" value="0" hidden></progress>
    <div class="db-row">
      <span class="db-which" id="dbWhich" role="group" aria-label="Result shown in the slider" hidden></span>
      <button type="button" id="dbLocalBtn">Fix on this PC</button>
      <button type="button" id="dbCloudBtn">Try cloud AI</button>
      <button type="button" id="dbChainBtn">Cloud AI on the on-PC result</button>
      <span class="spacer"></span>
      <button type="button" id="dbRestoreBtn" hidden title="Put the original back in the photo's place; the version that replaced it is kept next to it">Restore the original</button>
      <button type="button" id="dbReplaceBtn" disabled>Replace the original</button>
      <button type="button" class="primary" id="dbSaveBtn" disabled>Save as a copy</button>
    </div>
    <div class="db-hint" id="dbHint"></div>
  </div>
</dialog>
<!-- ---- end Fix blur and Enlarge ---- -->

<!-- ---- Queue (lib/Deblur.php queue()): the batch, Fix blur / Enlarge jobs, describing ---- -->
<dialog id="queueDlg" class="queue" aria-labelledby="qTitle">
  <div class="q-head">
    <h2 id="qTitle">Queue</h2>
    <span class="q-sub" id="qSub" role="status"></span>
    <button type="button" class="db-close" id="qClose" aria-label="Close Queue" title="Close (Esc). The work carries on.">×</button>
  </div>
  <div class="q-body">
    <section class="q-sec" id="qBatch" hidden>
      <h3>Batches</h3>
      <div id="qBatchLive" hidden>
      <div class="q-line" id="qBatchLine"></div>
      <progress id="qBatchProg" max="100" value="0" aria-label="Batch progress"></progress>
      <div class="q-line q-mute" id="qBatchCounts"></div>
      <div class="q-actions"><button type="button" id="qReviewBtn">Review the results so far</button> <button type="button" id="qStopBtn">Stop the batch</button></div>
      <div class="q-list" id="qBatchList"></div>
      </div>
      <div class="q-list" id="qHistList"></div>
    </section>
    <section class="q-sec">
      <h3 class="q-h">Single photos (Fix blur, Enlarge) <button type="button" id="qClearJobsBtn" title="Take every finished photo off this list. The photos and their saved copies stay.">Clear finished</button></h3>
      <div class="q-list" id="qJobs"></div>
    </section>
    <section class="q-sec">
      <h3>Describing photos</h3>
      <div class="q-line" id="qIndex"></div>
    </section>
  </div>
</dialog>

<!-- ---- Batch review (Deblur::batchReview / batchReplace): every photo with its versions ---- -->
<dialog id="reviewDlg" class="queue review" aria-labelledby="rvTitle">
  <div class="q-head">
    <h2 id="rvTitle">Review batch results</h2>
    <span class="q-sub" id="rvSub" role="status"></span>
    <button type="button" class="db-close" id="rvClose" aria-label="Close review" title="Close (Esc)">×</button>
  </div>
  <div class="q-body" id="rvBody"></div>
  <div class="rv-foot">
    <button type="button" id="rvPrev">‹ Previous</button>
    <span class="q-mute" id="rvPage"></span>
    <button type="button" id="rvNext">Next ›</button>
    <span class="spacer"></span>
    <label class="rv-only" id="rvOnlyRow"><input type="checkbox" id="rvOnlyWaiting"> <span id="rvOnlyText">Only the ones waiting for a choice</span></label>
    <span id="rvChosen" role="status"></span>
    <button type="button" id="rvAllAi" title="Replace every waiting photo's original with the version the AI picked, on every page (each original is kept beside its photo)">Use every AI pick</button>
    <button type="button" id="rvKeepRest" title="The photos with no version chosen keep their originals and leave this list">Keep the rest</button>
    <button type="button" id="rvClear">Clear choices</button>
    <button type="button" id="rvReplace" disabled>Replace the originals</button>
  </div>
</dialog>

<!-- ---- Clean up: fix the selected photos in a batch (Deblur::batchStart) ---- -->
<dialog id="batchDlg" class="batch" aria-labelledby="bTitle">
  <h2 id="bTitle">Fix selected photos</h2>
  <p id="bCount"></p>
  <label class="b-opt b-all"><input type="checkbox" id="bAll"> <span><strong>All fixes</strong> <span class="q-mute" id="bAllOrder">(remove blur, then correct colour, then enlarge the small ones)</span></span></label>
  <label class="b-opt"><input type="checkbox" id="bDeblur"> <span>Remove blur <span class="b-where" id="bWhereDeblur"></span> <span class="q-mute">(best on camera shake; one to several minutes per photo on this PC)</span></span></label>
  <label class="b-opt"><input type="checkbox" id="bColor"> <span>Correct colour and brightness <span class="b-where">· on this PC</span> <span class="q-mute">(Enhance's Auto; seconds per photo)</span></span></label>
  <label class="b-opt"><input type="checkbox" id="bEnlarge"> <span>Enlarge small photos <span class="b-where" id="bWhereEnlarge"></span> <span class="q-mute">(on this PC up to 2,400 px; photos up to 1,200 px get both 4× and 2×; seconds per photo)</span></span></label>
  <fieldset class="b-engine" id="bEngineSet">
    <legend>Remove blur and enlarge with</legend>
    <label><input type="radio" name="bEngine" value="quick"> <span><strong>Quick: this PC, then cloud AI</strong> <span class="b-rec">Recommended</span> <span class="q-mute">(colour corrected on this PC, then cloud AI removes the blur, which also brings a small photo up to about 2,500 pixels; skips the slow blur fix on this PC; one cloud request, about $0.05 a photo. In a test on family photos with people, it gave the best version most often.)</span></span></label>
    <div class="b-fal" id="bFalRow">
      <span class="q-mute">With Quick, also (fal.ai, each its own version for the AI pick):</span>
      <label><input type="checkbox" id="bFalSeedvr"> <span><strong>SeedVR2</strong> <span class="q-mute">for small and medium photos (up to about 3 megapixels; enlarged to about 2,400 pixels; about half a cent a photo)</span></span></label>
      <label><input type="checkbox" id="bFalTopaz"> <span><strong>Topaz Recover</strong> <span class="q-mute">for large photos, which cloud AI otherwise leaves out ($0.08 per 4 megapixels: about $0.16 to $0.40 a photo)</span></span></label>
      <span class="q-mute" id="bFalNote"></span>
    </div>
    <label><input type="radio" name="bEngine" value="local"> <span><strong>This PC</strong> <span class="q-mute">(free, slower; nothing leaves your PC. In that test, its blur fix and enlarging often made faces look waxy: let the AI pick choose, or check the faces)</span></span></label>
    <label><input type="radio" name="bEngine" value="cloud"> <span><strong>Cloud AI only</strong> <span class="q-mute">(Google Gemini: faster; about $0.05 for each blur fix or enlargement)</span></span></label>
    <label><input type="radio" name="bEngine" value="chain"> <span><strong>Both</strong> <span class="q-mute">(this PC first, then cloud AI on that result; both kept, to compare)</span></span></label>
    <div class="q-mute">Colour correction always runs on this PC; cloud AI never does it.</div>
  </fieldset>
  <p class="q-mute" id="bEngineNote"></p>
  <label class="b-opt b-all" style="border-bottom: none; border-top: 1px solid var(--line); padding: 8px 0 0;"><input type="checkbox" id="bAi"> <span><strong>Let AI pick the best version and size</strong> <span class="q-mute" id="bAiNote">(Claude compares every version, checking close-ups of faces for distortion; uses the Claude key that describes your photos)</span></span></label>
  <label class="b-opt" id="bAutoRow"><input type="checkbox" id="bAuto"> <span><strong>Use the AI's pick automatically</strong> <span class="q-mute">(as each photo finishes, the version the AI picks replaces its original; the original is kept beside it, so "Restore the original" can put it back. The review still shows every version.)</span></span></label>
  <p class="q-mute" id="bEstimate"></p>
  <p class="q-mute">One photo at a time, at low priority, so you can keep using Photo Finder or close it. Each fix is saved as its own copy next to the photo and, with more than one ticked, so is all of them together ("(fixed)"); the originals are not changed. Queue shows the progress; its "Review all results" shows every photo with its versions side by side, to choose which originals to replace.</p>
  <div class="b-status" id="bStatus" role="status"></div>
  <div class="b-row"><button type="button" id="bCancel">Cancel</button><button type="button" class="primary" id="bStart">Start</button></div>
</dialog>
<!-- ==== People (lib/People.php, faces.py: faces found and compared on this PC) ==== -->
<dialog id="peopleDlg" class="cleanup people" aria-labelledby="peTitle">
  <div class="cu-head">
    <h2 id="peTitle">People</h2>
    <span class="cu-status" id="peStatus" role="status"></span>
    <button type="button" id="peScanBtn" hidden>Find faces</button>
    <button type="button" id="peForgetBtn" hidden title="Delete every face found and every name given here (the names photos carry in their own metadata stay)">Forget all faces</button>
    <button type="button" class="cu-close" id="peClose" aria-label="Close People" title="Close (Esc)">×</button>
  </div>
  <div class="cu-progress" id="peProgress" hidden>
    <progress id="peProg" value="0" max="100"></progress>
    <span id="peProgTxt" role="status"></span>
    <button type="button" id="peStopBtn">Stop</button>
  </div>
  <div class="cu-tabs" role="tablist" aria-label="People">
    <button type="button" role="tab" data-pe-tab="who" aria-selected="true" aria-controls="peBody">Who is this?<span class="cu-count" id="peCountWho">–</span></button>
    <button type="button" role="tab" data-pe-tab="people" aria-selected="false" aria-controls="peBody">People<span class="cu-count" id="peCountPeople">–</span></button>
  </div>
  <div class="cu-body" id="peBody" role="tabpanel"></div>
  <datalist id="pePeopleList"></datalist>
</dialog>
<!-- ==== Share (lib/Share.php makes the copies; Windows' share window, a download or the clipboard takes them) ==== -->
<dialog id="shareDlg" class="batch share" aria-labelledby="shTitle">
  <h2 id="shTitle">Share</h2>
  <div class="sh-thumbs" id="shThumbs"></div>
  <label class="b-opt"><span>Size</span>
    <select id="shSize">
      <option value="full">Full size (the photo as it is)</option>
      <option value="small">Smaller copies, for email and messages (2,048 pixels)</option>
    </select></label>
  <label class="b-opt"><input type="checkbox" id="shLoc"> <span>Include the location <span class="q-mute">(where it was taken: GPS position and place names)</span></span></label>
  <p class="q-mute" id="shInfo" role="status" aria-live="polite"></p>
  <div class="b-status" id="shStatus" role="alert"></div>
  <div class="b-row sh-to">
    <button type="button" id="shFacebook" title="Save to your Downloads folder and open Facebook in a new tab, to add them to a post (Photo/video)">Facebook</button>
    <button type="button" id="shText" title="Save smaller copies to your Downloads folder and open Phone Link's Messages, to add them to a text (Image, then Browse this PC)">Text message</button>
    <button type="button" class="primary" id="shShare">Share…</button>
  </div>
  <div class="b-row">
    <button type="button" id="shClose">Close</button>
    <button type="button" id="shCopy" title="Copy the picture, to paste into an email, a document or a chat">Copy</button>
    <button type="button" id="shDownload">Download</button>
  </div>
  <p class="q-mute">Share… opens Windows' share window: email, nearby devices, Phone Link and the other apps on this PC that take photos. Facebook and Text message save the photos to your Downloads folder and open Facebook or Phone Link's Messages, where you add them from Downloads. Unless "Include the location" is ticked, the photos go as copies with it taken out. Your photos themselves are never changed.</p>
</dialog>
<!-- ==== Enhance view (opened from the lightbox; lib/Enhance.php saves the full-size photo) ==== -->
<dialog id="enhanceDlg" class="enhance" aria-labelledby="enhTitle">
  <div class="enh-wrap">
    <div class="enh-stage" id="enhStage">
      <div class="enh-frame" id="enhFrame">
        <div class="enh-view" id="enhView">
          <img id="enhBefore" alt="The original photo">
          <canvas id="enhAfter" role="img" aria-label="Preview of the enhanced photo"></canvas>
          <svg class="enh-spots" id="enhSpots" aria-hidden="true" preserveAspectRatio="none" hidden></svg>
        </div>
        <div class="enh-divider" aria-hidden="true"></div>
        <span class="enh-tag enh-tag-before" aria-hidden="true">Original</span>
        <span class="enh-tag enh-tag-after" aria-hidden="true">Enhanced</span>
        <div class="enh-cropbox" id="enhCropBox" hidden aria-hidden="true">
          <span class="enh-handle" data-h="nw"></span><span class="enh-handle" data-h="n"></span><span class="enh-handle" data-h="ne"></span>
          <span class="enh-handle" data-h="e"></span><span class="enh-handle" data-h="se"></span><span class="enh-handle" data-h="s"></span>
          <span class="enh-handle" data-h="sw"></span><span class="enh-handle" data-h="w"></span>
        </div>
      </div>
      <div class="enh-busy" id="enhBusy" role="status" aria-live="polite"></div>
    </div>
    <div class="enh-panel">
      <div class="enh-head">
        <h2 id="enhTitle">Enhance</h2>
        <button type="button" class="enh-close" id="enhClose" aria-label="Close Enhance (Esc)" title="Close (Esc)">×</button>
      </div>
      <p class="enh-name" id="enhName"></p>
      <div class="enh-section">
        <div class="enh-row">
          <label for="enhSplit">Compare</label>
          <output for="enhSplit" id="enhSplitOut">50%</output>
          <input type="range" id="enhSplit" min="0" max="100" step="1" value="50" aria-describedby="enhSplitHint">
          <span class="enh-ends" id="enhSplitHint" aria-hidden="true"><span>← more enhanced</span><span>more original →</span></span>
        </div>
        <div class="enh-buttons">
          <button type="button" id="enhToggle" aria-pressed="false">Show original</button>
          <button type="button" id="enhAuto" title="Settings worked out from this photo">Auto</button>
          <button type="button" id="enhReset" title="No changes: no crop, no spots removed, colour as it was">Reset</button>
        </div>
      </div>
      <div class="enh-section" id="enhCropSec">
        <div class="enh-tool-head"><h3>Crop</h3><output id="enhCropInfo" aria-live="polite">Not cropped</output></div>
        <div class="enh-buttons">
          <button type="button" id="enhCropBtn" aria-pressed="false" title="Show the whole photo with the crop box: drag its corners and edges, or drag inside it to move it">Crop</button>
          <button type="button" id="enhCropFind" title="For a scanned print: crop to the photo and leave out the scanner's white bed">Find the photo</button>
          <button type="button" id="enhCropReset" title="Keep the whole photo">No crop</button>
        </div>
        <div class="enh-row">
          <label for="enhAspect">Shape</label>
          <select id="enhAspect">
            <option value="">Free</option>
            <option value="orig">As the photo</option>
            <option value="1">Square</option>
            <option value="1.5">3:2 landscape</option>
            <option value="0.666667">2:3 portrait</option>
            <option value="1.333333">4:3 landscape</option>
            <option value="0.75">3:4 portrait</option>
            <option value="1.25">5:4 landscape</option>
            <option value="0.8">4:5 portrait</option>
            <option value="1.777778">16:9 wide</option>
          </select>
        </div>
      </div>
      <div class="enh-section" id="enhSpotSec">
        <div class="enh-tool-head"><h3>Spots and dust</h3><output id="enhSpotInfo" aria-live="polite">None removed</output></div>
        <div class="enh-buttons">
          <button type="button" id="enhSpotBtn" aria-pressed="false" title="Click a spot, speck or scratch on the photo to cover it; click a circle to put that spot back">Remove spots</button>
          <button type="button" id="enhDustBtn" title="Find small specks of dust in smooth areas such as the sky">Find dust</button>
          <button type="button" id="enhSpotUndo" title="Undo the last change to the spots (Ctrl+Z)">Undo</button>
          <button type="button" id="enhSpotClear" title="Put every spot back as it was">Clear</button>
        </div>
        <div class="enh-row">
          <label for="enhSpotSize">Spot size</label>
          <output for="enhSpotSize" id="enhSpotSizeOut"></output>
          <input type="range" id="enhSpotSize" min="2" max="80" step="1" value="12" aria-describedby="enhSpotNote">
        </div>
        <p class="enh-note" id="enhSpotNote">With Remove spots on, click each spot; the mouse wheel over the photo changes the size. Find dust leaves faces alone; check its circles and click any that are not dust.</p>
      </div>
      <div class="enh-section" id="enhSliders">
        <div class="enh-row"><label for="enh_brightness">Brightness</label><output for="enh_brightness" id="enh_brightness_out">0</output>
          <input type="range" id="enh_brightness" data-enh="brightness" min="-100" max="100" step="1" value="0"></div>
        <div class="enh-row"><label for="enh_contrast">Contrast</label><output for="enh_contrast" id="enh_contrast_out">0</output>
          <input type="range" id="enh_contrast" data-enh="contrast" min="-100" max="100" step="1" value="0"></div>
        <div class="enh-row"><label for="enh_warmth">Warmth</label><output for="enh_warmth" id="enh_warmth_out">0</output>
          <input type="range" id="enh_warmth" data-enh="warmth" min="-100" max="100" step="1" value="0" aria-describedby="enh_warmth_ends">
          <span class="enh-ends" id="enh_warmth_ends"><span>cooler</span><span>warmer</span></span></div>
        <div class="enh-row"><label for="enh_tint">Tint</label><output for="enh_tint" id="enh_tint_out">0</output>
          <input type="range" id="enh_tint" data-enh="tint" min="-100" max="100" step="1" value="0" aria-describedby="enh_tint_ends">
          <span class="enh-ends" id="enh_tint_ends"><span>greener</span><span>pinker</span></span></div>
        <div class="enh-row"><label for="enh_saturation">Saturation</label><output for="enh_saturation" id="enh_saturation_out">0</output>
          <input type="range" id="enh_saturation" data-enh="saturation" min="-100" max="100" step="1" value="0"></div>
        <div class="enh-row"><label for="enh_sharpen">Sharpen</label><output for="enh_sharpen" id="enh_sharpen_out">0</output>
          <input type="range" id="enh_sharpen" data-enh="sharpen" min="0" max="100" step="1" value="0" aria-describedby="enhSharpenNote"></div>
        <p class="enh-note" id="enhSharpenNote">Sharpen makes slightly soft photos look crisper. It cannot fix a photo that is badly out of focus or blurred by camera shake.</p>
      </div>
      <div class="enh-section enh-save">
        <p class="enh-hint" id="enhSaveHint" aria-live="polite"></p>
        <div class="enh-save-row">
          <button type="button" id="enhRestoreBtn" hidden title="Put the original back in the photo's place; the version that replaced it is kept next to it">Restore the original</button>
          <button type="button" id="enhReplaceBtn">Replace the original</button>
          <button type="button" class="primary" id="enhSave">Save as a copy</button>
        </div>
        <p class="enh-status" id="enhStatus" role="status" aria-live="polite"></p>
      </div>
    </div>
  </div>
</dialog>
<!-- ==== end Enhance view ==== -->

<div id="logPanel" class="log-panel">
  <div class="log-head">
    <strong>Indexing log</strong>
    <span class="log-spacer"></span>
    <label><input type="checkbox" id="logAutoScroll" checked> Auto-scroll</label>
    <label><input type="checkbox" id="logLive" checked> Live</label>
    <button type="button" id="logRefreshBtn">Refresh</button>
    <button type="button" id="logCloseBtn">×</button>
  </div>
  <pre id="logOutput">(loading…)</pre>
</div>

<!-- ---- Find photos on this PC and consolidate (lib/Consolidate.php) ---- -->
<dialog id="consolDlg" class="consol" aria-labelledby="consolTitle">
  <div class="dlg-head">
    <h2 id="consolTitle">Find photos on this PC</h2>
    <button type="button" id="consolClose" aria-label="Close">×</button>
  </div>
  <div class="dlg-body">
    <section data-step="start">
      <p class="cs-lead">Photo Finder looks for pictures that are not in your photo library yet: on your Desktop and in Downloads, Documents, Pictures, Videos, the rest of your user folder and OneDrive. You choose what to gather into the library; nothing moves until you confirm.</p>
      <ul class="cs-facts">
        <li>Program, game, code-project and website folders, app data, other cloud services' folders and folders other photo apps manage are left alone.</li>
        <li>OneDrive files that are only in the cloud are not downloaded while searching.</li>
        <li>Each file keeps its folder names, nothing is overwritten, copies already in the library are skipped, and every move can be undone.</li>
      </ul>
      <label class="cs-check"><input type="checkbox" id="consolDrives"> Also search this PC's other drives <span id="consolDrivesList"></span></label>
      <div class="cs-actions">
        <button type="button" class="primary" id="consolSearchBtn">Search</button>
        <button type="button" id="consolResumeBtn" hidden>Review the last search</button>
      </div>
      <div class="cs-info" id="consolStartInfo" role="status"></div>
      <div class="cs-runs" id="consolRuns"></div>
    </section>
    <section data-step="searching" hidden>
      <h3>Searching…</h3>
      <div class="cs-bar" role="progressbar" aria-label="Search progress" aria-valuemin="0" aria-valuemax="100" id="consolSearchBarWrap"><span id="consolSearchBar"></span></div>
      <div id="consolSearchText" role="status" aria-live="polite"></div>
      <div class="cs-sub" id="consolSearchSub"></div>
      <button type="button" id="consolSearchCancel">Stop searching</button>
    </section>
    <section data-step="review" hidden>
      <div id="consolSummary"></div>
      <div class="cs-toolbar">
        <label for="consolFilter">Show</label>
        <select id="consolFilter">
          <option value="all">All folders</option>
          <option value="sel">Ticked</option>
          <option value="unsel">Not ticked</option>
        </select>
        <button type="button" id="consolAll" title="Ticks every picture in the folders shown, except small program or web images and folders marked with a caution">Tick all</button>
        <button type="button" id="consolNone">Untick all</button>
      </div>
      <div id="consolGroups"></div>
      <details class="cs-skipped" id="consolSkipped">
        <summary>Folders that were not searched (<span id="consolSkippedN">0</span>)</summary>
        <div id="consolSkippedList"></div>
      </details>
    </section>
    <section data-step="moving" hidden>
      <h3 id="consolMoveTitle">Moving…</h3>
      <div class="cs-bar" role="progressbar" aria-label="Progress" aria-valuemin="0" aria-valuemax="100" id="consolMoveBarWrap"><span id="consolMoveBar"></span></div>
      <div id="consolMoveText" role="status" aria-live="polite"></div>
      <div class="cs-sub" id="consolMoveSub"></div>
      <button type="button" id="consolMoveCancel">Stop after this file</button>
    </section>
    <section data-step="done" hidden>
      <div id="consolDone"></div>
    </section>
  </div>
  <div class="dlg-foot cs-foot" id="consolFoot" hidden>
    <label for="consolTarget">Move into</label>
    <input id="consolTarget" type="text" spellcheck="false">
    <button type="button" id="consolNewSearch">New search</button>
    <button type="button" class="primary" id="consolMoveBtn">Move selected</button>
    <div class="hint" id="consolTargetHint">Each picture goes into a "From Desktop", "From Downloads", … folder there that keeps its original folder names.</div>
  </div>
</dialog>
<!-- ---- end of Find photos on this PC ---- -->

<div id="toast" class="toast" popover="manual" role="status" aria-live="polite"></div>

<script>
const $ = s => document.querySelector(s);
const $$ = s => document.querySelectorAll(s);

let indexing = false;
let lastResults = [];
let selectedIds = new Set();

function toast(msg, kind='ok', ms=3000) {
  const t = $('#toast');
  t.textContent = msg;
  t.className = 'toast show ' + kind;
  // Re-showing the popover puts it on top of the top layer, above any modal dialog that is open
  // (a plain fixed element stayed hidden behind Fix blur's window).
  if (t.showPopover) {
    try { t.hidePopover(); } catch (e) {}
    try { t.showPopover(); } catch (e) {}
  }
  clearTimeout(t._timer);
  t._timer = setTimeout(() => {
    t.classList.remove('show');
    if (t.hidePopover) setTimeout(() => { if (!t.classList.contains('show')) try { t.hidePopover(); } catch (e) {} }, 250);
  }, ms);
}

async function api(action, opts = {}) {
  const url = 'api.php?action=' + encodeURIComponent(action) + (opts.qs ? '&' + opts.qs : '');
  const init = { method: opts.body ? 'POST' : 'GET' };
  if (opts.body) {
    init.headers = { 'Content-Type': 'application/json' };
    init.body = JSON.stringify(opts.body);
  }
  const r = await fetch(url, init);
  const data = await r.json();
  if (!r.ok) throw new Error(data.error || ('HTTP ' + r.status));
  return data;
}

// How the page was last set up (order, details on/off, slideshow options...), saved with Photo
// Finder's own settings: the browser's storage belongs to one address, and the port can change.
const prefs = {
  saved: <?= json_encode((object)pf_display_load(), JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?>,
  changed: {}, timer: null,
  get(k) { return Object.hasOwn(this.saved, k) ? this.saved[k] : null; },
  set(k, v) {
    v = String(v);
    if (this.get(k) === v) return;
    this.saved[k] = this.changed[k] = v;
    clearTimeout(this.timer);
    this.timer = setTimeout(() => this.send(), 300);
  },
  send() {
    clearTimeout(this.timer);
    if (!Object.keys(this.changed).length) return;
    const body = JSON.stringify(this.changed);
    this.changed = {};
    // keepalive: still sent when the page is being closed.
    fetch('api.php?action=display_save', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body, keepalive: true }).catch(() => {});
  },
};
addEventListener('pagehide', () => prefs.send());
// Up to 1.0.42 these were in the browser's storage: bring them over once.
if (!Object.keys(prefs.saved).length) {
  for (const k of Object.keys(localStorage)) if (k.startsWith('pf.')) prefs.set(k, localStorage.getItem(k));
}

let shownIndexed = null, lastNewPhotosRefresh = 0;   // showNewPhotos: what the gallery last showed
function setStats(s) {
  if (!s) return;
  if (shownIndexed === null || s.indexed < shownIndexed) shownIndexed = s.indexed;   // the gallery's starting point (showNewPhotos); deletions lower it
  $('#pill-total .num').textContent = s.total;
  $('#pill-indexed .num').textContent = s.indexed;
  $('#pill-pending .num').textContent = s.pending;
  $('#pill-errors .num').textContent = s.errors;
  if ('exported' in s) {
    $('#pill-exported .num').textContent = s.exported;
    $('#pill-exported').title = `${s.exported} embedded, ${s.export_pending} pending, ${s.export_errors} errors`;
  }
  if ('with_location' in s) {
    $('#pill-geo .num').textContent = s.with_location;
    $('#pill-geo').title = `${s.with_location} have GPS` + ('with_place' in s ? ` (${s.with_place} named by place: search a town, state or country)` : '') + `, ${s.with_date} have capture date (of ${s.total} total)`;
  }
  if ('videos' in s) {
    // Videos: the count in the header, and the Photos / Videos switch, once there are any.
    $('#pill-videos .num').textContent = s.videos;
    $('#pill-videos').hidden = !s.videos;
    $('#mediaSwitch').hidden = !s.videos && !view.media;
  }
}

async function refreshStats() {
  try { setStats(await api('stats')); } catch (e) {}
}

function renderResults(rows) {
  const grid = $('#results');
  const empty = $('#empty');
  lastResults = rows;
  grid.innerHTML = '';
  // Drop any selected ids that are no longer in the result set (an empty one too: nothing chosen
  // may stay selected out of sight). After Select all, every photo the view matches stays
  // selected, loaded on screen or not.
  const present = new Set(rows.map(r => r.id));
  const keep = view.matchIds || present;
  selectedIds.forEach(id => { if (!keep.has(id)) selectedIds.delete(id); });
  if (!rows.length) {
    updateSelBar();
    empty.style.display = 'block';
    const within = view.days === 1 ? 'the last day' : 'the last ' + view.days + ' days';
    const kind = view.media === 'video' ? 'videos' : 'photos';
    empty.textContent = view.only === 'fixed'
      ? (view.media === 'video' ? 'Videos are not fixed. Choose "Photos and videos" or "Photos" to see the fixed photos.' : 'No photo here has been replaced by a fix (or every original was put back). Choose "All" under Show to see every photo.')
      : view.only
      ? (view.media === 'video' ? 'Videos are not fixed. Choose "Photos and videos" or "Photos" to see the fixed photos.' : 'No fixed photo here had this kind of fix. (For photos fixed before Photo Finder 1.0.20, which fixes were used was not always recorded.) Choose "All" under Show to see every photo.')
      : view.days
      ? ($('#q').value ? 'No matches were updated in ' + within + '.' : 'No ' + kind + ' were updated in ' + within + '.') + ' Choose "All" under Show to see every one.'
      : view.media === 'video'
      ? ($('#q').value ? 'No videos match. Choose "Photos and videos" to search your photos too.' : 'No videos in your photo folders yet. Videos are added with your photos when "Include videos" is on in Settings.')
      : view.media === 'photo' && $('#q').value
      ? 'No photos match. Choose "Photos and videos" to search your videos too.'
      : $('#q').value
      ? 'No matches. Try different words, or make sure indexing has run.'
      : 'No photos indexed yet. Open Settings → add a folder → click Scan → click Start indexing.';
    return;
  }
  empty.style.display = 'none';
  const frag = document.createDocumentFragment();
  const heads = groupHeadings(rows);
  rows.forEach((row, idx) => {
    if (heads.has(idx)) {
      const g = heads.get(idx);
      const h = document.createElement('h2');
      h.className = 'group-head';
      h.dataset.start = idx;
      h.dataset.count = g.count;
      const lab = document.createElement('label');
      const gcb = document.createElement('input');
      gcb.type = 'checkbox';
      gcb.className = 'group-sel';
      gcb.title = 'Select every photo in ' + g.label;
      gcb.addEventListener('change', () => toggleGroup(idx, gcb.checked));
      lab.appendChild(gcb);
      lab.appendChild(document.createTextNode(g.label));
      h.appendChild(lab);
      const c = document.createElement('span');
      c.className = 'group-count';
      c.textContent = groupCountText(g.count - (g.videos || 0), g.videos || 0) + (g.more ? '+' : '');
      h.appendChild(c);
      frag.appendChild(h);
    }
    const card = document.createElement('div');
    card.className = 'card' + (selectedIds.has(row.id) ? ' selected' : '');
    card.dataset.id = row.id;
    const snip = row.snip || row.description || '';
    card.innerHTML = `
      <div class="card-tools">
        <input type="checkbox" class="sel" title="Select"${selectedIds.has(row.id) ? ' checked' : ''}>
        <button type="button" class="del" title="Move this photo, with its saved versions and kept original, to the Recycle Bin">🗑</button>
      </div>
      <div class="imgwrap" data-idx="${idx}">
        <img loading="lazy" src="thumb.php?id=${row.id}${row.v ? '&v=' + row.v : ''}" alt="">
      </div>
      <div class="meta">
        <div class="desc">${snip}</div>
        <div class="path">${escapeHtml(row.path)}</div>
      </div>`;
    if (row.original_id) {
      // Fixed photo: its kept original beside it; a click compares them large (Compare).
      const w = card.querySelector('.imgwrap');
      w.classList.add('pair');
      w.title = 'Compare the original and the fixed photo';
      w.innerHTML = `<figure><img loading="lazy" alt="" src="thumb.php?id=${row.original_id}"><figcaption>Original</figcaption></figure>`
        + `<figure><img loading="lazy" alt="" src="thumb.php?id=${row.id}${row.v ? '&v=' + row.v : ''}"><figcaption>Now</figcaption></figure>`;
      w.addEventListener('click', () => dbOpen(row, 'review'));
    } else {
      card.querySelector('.imgwrap').addEventListener('click', () => openLightbox(idx));
    }
    if (row.media === 'video') {
      const w = card.querySelector('.imgwrap'), p = document.createElement('span'), b = document.createElement('span');
      p.className = 'vid-play';
      b.className = 'vid-badge';
      b.textContent = '▶ ' + (fmtDuration(row.duration) || 'video');
      w.title = 'Play this video';
      w.append(p, b);
    }
    const fx = fixList(row);
    if (fx.length) {
      const line = document.createElement('div');
      line.className = 'fixes';
      line.textContent = '✦ ' + fixesLine(fx);
      line.title = fx.map(fixFull).join('\n');
      card.querySelector('.meta').insertBefore(line, card.querySelector('.path'));
      if (!row.original_id) {
        const m = document.createElement('span');
        m.className = 'fix-mark';
        m.textContent = '✦ Fixed';
        card.querySelector('.imgwrap').appendChild(m);
      }
    }
    card.querySelector('.sel').addEventListener('change', e => {
      e.stopPropagation();
      toggleSelect(row.id, e.target.checked);
    });
    card.querySelector('.del').addEventListener('click', async e => {
      e.stopPropagation();
      if (!(await deleteAsk([row.id], row.path))) return;
      await deletePhotos([row.id]);
      renderResults(lastResults);
    });
    frag.appendChild(card);
  });
  grid.appendChild(frag);
  syncGroupChecks();
  updateSelBar();
}

// ---- What fixed a photo (lib/Fixes.php): row.fixes, oldest first ----
function fixList(r) {
  let f = r ? r.fixes : null;
  if (typeof f === 'string') { try { f = JSON.parse(f); } catch (e) { f = null; } }
  return Array.isArray(f) ? f.filter(x => x && x.what) : [];
}
const fixShort = f => f.what + (f.where ? ' ' + f.where : '');
const fixWords = f => fixShort(f) + (f.detail ? ' (' + f.detail + ')' : '');   // with its settings
const fixesLine = list => list.map(fixShort).join('; then ');
const fixDims = s => s[0].toLocaleString() + ' × ' + s[1].toLocaleString();
// One fix in full: what, how it was chosen, when, the size before and after.
function fixFull(f) {
  const how = [];
  if (f.via) how.push(f.via === 'Batch' ? 'in a batch' : 'with ' + f.via);
  if (f.pick === 'auto') how.push('the AI’s pick, used automatically');
  else if (f.pick === 'ai') how.push('the AI’s pick');
  const parts = [fixWords(f) + (how.length ? ' (' + how.join(', ') + ')' : '')];
  if (f.at) parts.push(new Date(f.at * 1000).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }));
  if (Array.isArray(f.from) && Array.isArray(f.to) && (f.from[0] !== f.to[0] || f.from[1] !== f.to[1])) {
    parts.push(fixDims(f.from) + ' → ' + fixDims(f.to) + ' px' + (f.to[0] * f.to[1] < f.from[0] * f.from[1] ? ', smaller than the original' : ''));
  }
  if (f.note) parts.push(f.note);
  return parts.join(' · ');
}

function escapeHtml(s) {
  return String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

// ---- Order and grouping of the photo grid ----
// sort_date (from the server) is the camera date "YYYY-MM-DDTHH:MM:SS", or just "YYYY" when only
// the photo's folder gives a year, or null when nothing does.
const view = {
  sort: prefs.get('pf.sort') || 'new',
  group: prefs.get('pf.group') || 'month',
  days: 0,          // Show: only photos updated in the last N days (0 = all). Not kept: a filter left on would hide photos next time.
  only: '',         // Show: 'fixed' = only photos a fix replaced, each beside its kept original
  media: '',        // the Photos / Videos switch: 'photo', 'video' or '' (both). Not kept, like Show.
  autoSort: null,   // the order to go back to when the filter is turned off, if choosing it switched to "Recently updated first"
  more: false,
  loading: false,
};
const dateOf = d => d && d.length >= 10 ? new Date(+d.slice(0, 4), +d.slice(5, 7) - 1, +d.slice(8, 10), +(d.slice(11, 13) || 0), +(d.slice(14, 16) || 0)) : null;
const fmt = (d, opts) => d.toLocaleDateString(undefined, opts);
// "Recently updated first" is grouped by the day of the change, whatever the date grouping.
function updatedGroup(row) {
  if (!row.updated_at) return { key: 'none', label: 'Not updated' };
  const t = new Date(row.updated_at * 1000);
  const day = new Date(t.getFullYear(), t.getMonth(), t.getDate());
  const today = new Date(); today.setHours(0, 0, 0, 0);
  const ago = Math.round((today - day) / 864e5);
  const label = ago === 0 ? 'Updated today' : ago === 1 ? 'Updated yesterday' : 'Updated ' + fmt(day, { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' });
  return { key: day.getFullYear() + '-' + day.getMonth() + '-' + day.getDate(), label };
}
function groupOf(row) {
  if (view.sort === 'updated' && view.group !== 'folder') return updatedGroup(row);
  const d = row.sort_date || '';
  const exact = d.length >= 10;
  switch (view.group) {
    case 'folder': {
      const dir = row.path.replace(/\\/g, '/').replace(/\/[^/]*$/, '');
      return { key: dir, label: dir.split('/').slice(-2).join(' › ') };
    }
    case 'year':
      return d ? { key: d.slice(0, 4), label: d.slice(0, 4) } : { key: 'none', label: 'No date' };
    case 'day':
      if (exact) return { key: d.slice(0, 10), label: fmt(dateOf(d), { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' }) };
      return d ? { key: d, label: d + ' (no exact date)' } : { key: 'none', label: 'No date' };
    default:   // month; also the fallback for photos without an exact date in 'event'
      if (exact) return { key: d.slice(0, 7), label: fmt(dateOf(d), { month: 'long', year: 'numeric' }) };
      return d ? { key: d, label: d + ' (no exact date)' } : { key: 'none', label: 'No date' };
  }
}
/** "12 photos", "3 videos", "12 photos, 3 videos". */
function groupCountText(photos, videos) {
  const p = photos ? photos + (photos === 1 ? ' photo' : ' photos') : '', v = videos ? videos + (videos === 1 ? ' video' : ' videos') : '';
  return [p, v].filter(Boolean).join(', ') || '0 photos';
}
/** Map of row index => {label, count, videos, more} for each row that starts a group. */
function groupHeadings(rows) {
  const out = new Map();
  if (view.group === 'none' || (view.sort === 'relevance' && $('#q').value.trim())) return out;
  let start = -1, key = null, label = '', prev = null, first = null;
  const close = end => {
    if (start < 0) return;
    let l = label;
    if (view.group === 'event' && first && prev) {   // event: show its date range
      const a = fmt(first, { day: 'numeric', month: 'short', year: 'numeric' }), b = fmt(prev, { day: 'numeric', month: 'short', year: 'numeric' });
      l = a === b ? fmt(first, { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' }) : (view.sort === 'old' ? a + ' – ' + b : b + ' – ' + a);
    }
    const videos = rows.slice(start, end).filter(isVideoRow).length;
    out.set(start, { label: l, count: end - start, videos, more: false });
  };
  rows.forEach((row, i) => {
    let k, lab;
    const d = dateOf(row.sort_date);
    if (view.group === 'event' && d && view.sort !== 'updated') {
      // A new event starts after a gap of more than 12 hours between photos.
      const gap = prev ? Math.abs(d - prev) / 36e5 : Infinity;
      k = gap > 12 || key === null || String(key).startsWith('x') ? 'e' + i : key;
      lab = '';
    } else {
      const g = groupOf(row); k = 'x' + g.key; lab = g.label;
    }
    if (k !== key) { close(i); start = i; key = k; label = lab; first = d; }
    prev = d || prev;
  });
  close(rows.length);
  // The last group may continue on the next page.
  if (view.more && out.size) { const last = [...out.keys()].pop(); out.get(last).more = true; }
  return out;
}

// ---- Selection + deletion ----
function updateSelBar() {
  const n = selectedIds.size;
  $('#selCount').textContent = n.toLocaleString() + ' selected';
  $('#viewSelNoneBtn').disabled = !n;
  $('#selbar').classList.toggle('show', n > 0);
  $('#selDeleteBtn').textContent = n > 1 ? `Delete selected (${n})` : 'Delete selected';
  $('#selFixBtn').textContent = n > 1 ? `Fix selected (${n})…` : 'Fix selected…';
  $('#selShareBtn').textContent = n > 1 ? `Share selected (${n})…` : 'Share selected…';
}

function toggleSelect(id, on) {
  if (on) selectedIds.add(id); else selectedIds.delete(id);
  const card = document.querySelector(`.card[data-id="${id}"]`);
  if (card) {
    card.classList.toggle('selected', on);
    const cb = card.querySelector('.sel');
    if (cb) cb.checked = on;
  }
  syncGroupChecks();
  updateSelBar();
}

// Each group heading's tick box: ticked when all its photos are selected, half when some are.
function syncGroupChecks() {
  document.querySelectorAll('#results .group-head').forEach(h => {
    const start = +h.dataset.start;
    const ids = lastResults.slice(start, start + +h.dataset.count).map(r => r.id);
    const n = ids.filter(id => selectedIds.has(id)).length;
    const cb = h.querySelector('.group-sel');
    if (!cb) return;
    cb.checked = n > 0 && n === ids.length;
    cb.indeterminate = n > 0 && n < ids.length;
  });
}
// The page shows selectedIds without being drawn again (so it keeps its place).
function syncSelectionUI() {
  document.querySelectorAll('#results .card').forEach(card => {
    const on = selectedIds.has(card.dataset.id);
    card.classList.toggle('selected', on);
    const cb = card.querySelector('.sel');
    if (cb) cb.checked = on;
  });
  syncGroupChecks();
  updateSelBar();
}
// A group heading's tick box: every photo in the group. A group that goes on past the photos
// loaded so far is loaded to its end first.
async function toggleGroup(start, on) {
  let g = groupHeadings(lastResults).get(start);
  for (let i = 0; on && g && g.more && view.more && i < 50; i++) {
    while (view.loading) await new Promise(r => setTimeout(r, 100));
    await doSearch(true);
    g = groupHeadings(lastResults).get(start);
  }
  if (!g) return;
  lastResults.slice(start, start + g.count).forEach(r => { if (on) selectedIds.add(r.id); else selectedIds.delete(r.id); });
  syncSelectionUI();
}

/** Recycle the given photo ids (files → Recycle Bin) and drop them from the
 *  in-memory result set. Does NOT re-render — callers refresh as needed. */
// The gallery's Delete question. The gallery shows each picture once, so a photo's saved versions
// (Fix blur, Enlarge, batches) and its kept original are not on view: they go with it, and the
// question says so.
async function deleteAsk(ids, path) {
  let v = { versions: 0, originals: 0, names: [] };
  try { v = await api('delete_preview', { body: { ids } }); } catch (e) {}
  const one = ids.length === 1;
  let q = one ? 'Move this photo to the Recycle Bin?\n\n' + (path || '') : `Move ${ids.length} selected photos to the Recycle Bin?`;
  if (v.versions) {
    const saved = v.versions - v.originals, parts = [];
    if (saved) parts.push(saved + (saved === 1 ? ' saved version' : ' saved versions'));
    if (v.originals) parts.push(v.originals + (v.originals === 1 ? ' kept original' : ' kept originals'));
    q += '\n\n' + (one ? 'With it: ' : 'With them: ') + parts.join(' and ') + '.\n'
      + v.names.join('\n') + (v.versions > v.names.length ? `\n…and ${v.versions - v.names.length} more` : '');
  }
  return confirm(q);
}

async function deletePhotos(ids) {
  if (!ids.length) return null;
  try {
    const r = await api('delete_files', { body: { ids, with_versions: true } });
    const removed = new Set(r.deleted_ids || []);
    if (removed.size) {
      lastResults = lastResults.filter(x => !removed.has(x.id));
      removed.forEach(id => selectedIds.delete(id));
    }
    if (r.stats) setStats(r.stats);
    const failN = (r.failed || []).length;
    if (r.deleted) {
      const vn = r.versions_deleted || 0;
      toast(`Moved ${r.deleted} photo${r.deleted === 1 ? '' : 's'}`
        + (vn ? ` and ${vn} saved version${vn === 1 ? '' : 's'}` : '') + ' to the Recycle Bin'
        + (failN ? ` — ${failN} failed` : ''), failN ? 'err' : 'ok');
    } else {
      toast(failN ? `Delete failed: ${r.failed[0].error}` : 'Nothing deleted', 'err');
    }
    return r;
  } catch (e) { toast(e.message, 'err'); return null; }
}

// Select all: every photo the view matches (its search and Show filter), every page, not only the
// ones loaded so far, so Fix selected (Enhance's colour correction among the fixes), Share and
// Delete can take a whole search or the whole library.
async function matchingIds() {
  const q = $('#q').value.trim();
  const sort = view.group === 'folder' ? 'folder' : view.sort;
  try {
    const r = await api('search_ids', { qs: 'q=' + encodeURIComponent(q) + '&sort=' + sort + '&days=' + view.days + '&only=' + view.only + '&media=' + view.media });
    view.matchIds = new Set(r.ids);
    return r.ids;
  } catch (e) { toast(e.message, 'err'); return null; }
}
async function selectAllMatching() {
  const ids = await matchingIds();
  if (!ids) return;
  ids.forEach(id => selectedIds.add(id));
  syncSelectionUI();
  if (ids.length > lastResults.length) toast(`All ${ids.length.toLocaleString()} photos selected, including the ones further down.`, 'ok');
}
// Invert: of every photo the view matches (all pages), the unselected ones become the selection.
async function invertSelection() {
  const ids = await matchingIds();
  if (!ids) return;
  const next = ids.filter(id => !selectedIds.has(id));
  selectedIds.clear();
  next.forEach(id => selectedIds.add(id));
  syncSelectionUI();
}
function selectNone() {
  selectedIds.clear();
  view.matchIds = null;
  syncSelectionUI();
}
$('#selAllBtn').addEventListener('click', selectAllMatching);
$('#viewSelAllBtn').addEventListener('click', selectAllMatching);
$('#selInvertBtn').addEventListener('click', invertSelection);
$('#viewSelInvertBtn').addEventListener('click', invertSelection);
$('#viewSelNoneBtn').addEventListener('click', selectNone);
$('#selClearBtn').addEventListener('click', selectNone);
$('#selDeleteBtn').addEventListener('click', async () => {
  const ids = [...selectedIds];
  if (!ids.length) return;
  const only = ids.length === 1 ? lastResults.find(x => x.id === ids[0]) : null;
  if (!(await deleteAsk(ids, only ? only.path : ''))) return;
  $('#selDeleteBtn').disabled = true;
  await deletePhotos(ids);
  renderResults(lastResults);
  $('#selDeleteBtn').disabled = false;
});

let lbIndex = -1;
let lbSeq = 0;

function lbStatus(text) {
  const s = $('#lbStatus');
  s.textContent = text;
  s.classList.toggle('show', !!text);
}

// Shows photo r in the viewer. The caption changes at once, so the picture must never lag behind
// it: a browser keeps painting the previous image until a new one has loaded, which for a OneDrive
// file that is only in the cloud can take seconds (the viewer then showed one photo under another
// photo's description). So the previous picture is hidden straight away, the photo's own thumbnail
// (usually cached) stands in, and the full-size file replaces it when it arrives. Answers for a
// photo the viewer has already moved past are ignored.
// ---- Videos (lib/Video.php): played here; a format or codec the browser cannot play comes as the
// playback copy the worker made (or api video_play makes now) ----
const isVideoRow = r => !!r && r.media === 'video';
function fmtDuration(s) {
  if (s == null || s === '') return '';
  s = Math.round(+s);
  const h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = s % 60;
  return h ? `${h}:${String(m).padStart(2, '0')}:${String(x).padStart(2, '0')}` : `${m}:${String(x).padStart(2, '0')}`;
}
let lbVidSeq = 0;
function lbStopVideo() {
  const v = $('#lbVideo');
  lbVidSeq++;
  if (v.getAttribute('src')) { v.pause(); v.removeAttribute('src'); v.load(); }
  v.hidden = true;
  $('#lightbox').classList.remove('is-video');
}
// The video takes the room above the description, which grows as its details load (lbLoadDetails).
function lbFitVideo() {
  const v = $('#lbVideo');
  if (v.hidden) return;
  // Above the description and details; with Info off, down to the bottom of the window.
  const bottom = $('#lightbox').classList.contains('no-meta') ? window.innerHeight : document.querySelector('#lightbox .lb-meta').getBoundingClientRect().top;
  v.style.height = Math.max(160, Math.floor(bottom - v.getBoundingClientRect().top - 8)) + 'px';
}
new ResizeObserver(lbFitVideo).observe(document.querySelector('#lightbox .lb-meta'));
window.addEventListener('resize', lbFitVideo);

async function lbShowVideo(r) {
  const v = $('#lbVideo'), img = $('#lbImg');
  lbSeq++;   // drop late answers for the photo shown before
  lbStopVideo();
  const seq = lbVidSeq;
  img.hidden = true;
  img.removeAttribute('src');
  $('#lightbox').classList.add('is-video');
  v.hidden = false;
  lbFitVideo();
  v.poster = 'thumb.php?id=' + r.id + '&poster=1';
  v.dataset.copy = '';
  lbStatus('');
  const play = async copy => {
    const slow = setTimeout(() => { if (seq === lbVidSeq) lbStatus(copy ? 'Getting this video ready to play here (converting it once)…' : 'Loading video…'); }, 600);
    try {
      const p = await api('video_play', { qs: 'id=' + encodeURIComponent(r.id) + (copy ? '&copy=1' : '') });
      if (seq !== lbVidSeq) return;
      v.dataset.copy = p.copy ? '1' : '';
      v.src = p.url;
      lbStatus('');
    } catch (e) {
      if (seq === lbVidSeq) lbStatus(e.message);
    } finally { clearTimeout(slow); }
  };
  v.onerror = () => {
    if (seq !== lbVidSeq || !v.getAttribute('src')) return;
    if (!v.dataset.copy) play(true);   // the browser cannot play the original: the playback copy
    else lbStatus('This video could not be played.');
  };
  await play(false);
}

function lbShowImage(r) {
  lbStopVideo();
  const img = $('#lbImg');
  img.hidden = false;
  const seq = ++lbSeq;
  const v = r.v ? '&v=' + r.v : '';
  const mine = () => seq === lbSeq && img.src.includes('id=' + r.id);
  let stage = 'thumb';
  img.classList.add('lb-pending');
  lbStatus('');
  const slow = setTimeout(() => { if (seq === lbSeq && stage !== 'done') lbStatus('Loading photo…'); }, 600);
  const toFull = () => { stage = 'full'; img.src = 'file.php?id=' + r.id + v; };
  img.onload = () => {
    if (!mine()) return;
    img.classList.remove('lb-pending');
    if (stage === 'thumb') { toFull(); return; }
    stage = 'done';
    clearTimeout(slow);
    lbStatus('');
  };
  img.onerror = () => {
    if (!mine()) return;
    if (stage === 'thumb') { toFull(); return; }   // no preview: wait for the full-size file instead
    stage = 'done';
    clearTimeout(slow);
    lbStatus(img.classList.contains('lb-pending')
      ? 'This photo could not be loaded. It may have been moved, or OneDrive may be offline.'
      : 'The full-size photo could not be loaded; this is the preview.');
  };
  img.src = 'thumb.php?id=' + r.id + v;
}

function openLightbox(idx) {
  if (idx < 0 || idx >= lastResults.length) return;
  lbIndex = idx;
  const r = lastResults[idx];
  const video = isVideoRow(r);
  if (video) lbShowVideo(r); else lbShowImage(r);
  // Enlarge is for small photos; when the size is not known the server decides.
  $('#lbEnlBtn').hidden = video || !!(r.width && r.height && Math.max(r.width, r.height) > DB_ENLARGE_MAX);
  // Fix blur, Enhance, Rotate, Flip and Faces are for photos.
  ['#lbRotL', '#lbRotR', '#lbFlipBtn', '#lbFixBtn', '#lbEnhBtn', '#lbFacesBtn'].forEach(s => { $(s).hidden = video; });
  $('#lbKeys').textContent = video
    ? 'Arrow keys: navigate · Space: play / pause · I: toggle info · P: slideshow · Enter: full screen · E: edit · S: share · Esc: close'
    : 'Arrow keys: navigate · R / Shift+R: rotate · M: flip · I: toggle info · P: slideshow · Enter: full screen · E: edit · F: faces · S: share · Esc: close';
  $('#lbShareBtn').title = video ? 'Share this video: Facebook, email, nearby devices and other apps, or download (S)' : 'Share this photo: Facebook, a text message, email, nearby devices and other apps, copy or download (S)';
  $('#lbDelBtn').title = video ? 'Move this video to the Recycle Bin (Del)' : 'Move this photo, with its saved versions and kept original, to the Recycle Bin (Del)';
  $('#lbDesc').textContent = r.description || '';
  $('#lbFaces').textContent = r.faces ? '👤 people: ' + r.faces : '';
  $('#lbTags').textContent = r.tags ? 'tags: ' + r.tags : '';
  // Date + GPS line. Coordinates link to OpenStreetMap.
  const where = [];
  if (r.taken_at) where.push('📅 ' + String(r.taken_at).replace('T', ' '));
  if (r.lat != null && r.lon != null) {
    const lat = (+r.lat).toFixed(6), lon = (+r.lon).toFixed(6);
    const url = `https://www.openstreetmap.org/?mlat=${lat}&mlon=${lon}#map=15/${lat}/${lon}`;
    // The place (Places: the town, state and country its GPS is in or near), then the map link.
    const place = [...new Set([r.place_city, r.place_state, r.place_country].filter(Boolean))].join(', ');
    where.push(`📍 ${place ? escapeHtml(place) + ' · ' : ''}<a href="${url}" target="_blank" rel="noopener" style="color:var(--accent);text-decoration:none;">${lat}, ${lon}</a>`);
  }
  $('#lbWhere').innerHTML = where.join(' · ');
  $('#lbPath').textContent = r.path;
  lbLoadDetails(r);
  lbFacesLoad();
  $('#lbCounter').textContent = (idx + 1) + ' / ' + lastResults.length;
  $('#lbPrev').style.visibility = idx > 0 ? 'visible' : 'hidden';
  $('#lbNext').style.visibility = idx < lastResults.length - 1 ? 'visible' : 'hidden';
  closeEditor();
  if (!$('#lightbox').open) $('#lightbox').showModal();
}

// The photo's own details, read from the file (api photo_details): size, DPI, print size, file
// size and type, colour space; camera, lens and exposure; dates and rotation; GPS altitude.
let lbDetSeq = 0;
async function lbLoadDetails(r) {
  const seq = ++lbDetSeq, el = $('#lbDetails');
  el.textContent = '';
  let d;
  try { d = await api('photo_details', { qs: 'id=' + encodeURIComponent(r.id) }); } catch (e) { return; }
  if (seq !== lbDetSeq) return;
  if (!d.exists) { el.textContent = 'The file is not on disk (it was moved, or OneDrive is offline).'; return; }
  if (d.video) {
    const vid = [], vfile = [];
    if (d.width && d.height) vid.push(`${d.width.toLocaleString()} × ${d.height.toLocaleString()} px`);
    if (d.duration != null) vid.push(fmtDuration(d.duration));
    if (d.bytes) vid.push(cuFmtSize(d.bytes));
    if (d.type) vid.push(d.type);
    if (d.taken) vfile.push('recorded ' + d.taken);
    if (d.modified) vfile.push('file modified ' + new Date(d.modified * 1000).toLocaleString());
    [['🎬 ', vid], ['🗂 ', vfile]].forEach(([icon, parts]) => {
      if (!parts.length) return;
      const line = document.createElement('div');
      line.textContent = icon + parts.join(' · ');
      el.appendChild(line);
    });
    return;
  }
  const img = [], cam = [], file = [];
  if (d.width && d.height) {
    img.push(`${d.width.toLocaleString()} × ${d.height.toLocaleString()} px (${(d.width * d.height / 1e6).toFixed(1)} MP)`);
    if (d.dpi) img.push(d.dpi + ' dpi');
    img.push(`prints ${(d.width / 300).toFixed(1)} × ${(d.height / 300).toFixed(1)} in at 300 dpi`);
  }
  if (d.bytes) img.push(cuFmtSize(d.bytes));
  if (d.type) img.push(d.type);
  if (d.color) img.push(d.color === 'uncalibrated' ? 'colour space not set' : d.color);
  if (d.camera) cam.push(d.camera);
  if (d.lens) cam.push(d.lens);
  if (d.aperture) cam.push(d.aperture);
  if (d.shutter) cam.push(d.shutter);
  if (d.iso) cam.push('ISO ' + d.iso);
  if (d.focal) cam.push(d.focal + (d.focal35 ? ` (${d.focal35} in 35 mm terms)` : ''));
  if (d.flash) cam.push('flash ' + d.flash);
  if (d.taken) file.push('taken ' + d.taken.replace(/^(\d{4}):(\d{2}):(\d{2})/, '$1-$2-$3'));
  if (d.modified) file.push('file modified ' + new Date(d.modified * 1000).toLocaleString());
  if (d.rotation) file.push('shown ' + d.rotation + ' (orientation tag)');
  if (d.software) file.push('software: ' + d.software);
  [['🖼 ', img], ['📷 ', cam], ['🗂 ', file]].forEach(([icon, parts]) => {
    if (!parts.length) return;
    const line = document.createElement('div');
    line.textContent = icon + parts.join(' · ');
    el.appendChild(line);
  });
  if (d.alt != null && r.lat != null) $('#lbWhere').append(` · ⛰ ${Math.round(d.alt).toLocaleString()} m altitude`);
  // Replaced by a fix: the original is kept beside it, and can be put back.
  r._kept = d.kept_original || null;
  const fx = fixList(d);
  r.fixes = fx;
  fx.forEach(f => {
    const line = document.createElement('div');
    line.className = 'lb-fix';
    line.textContent = '✦ Fixed: ' + fixFull(f);
    el.appendChild(line);
  });
  if (d.kept_original) {
    const line = document.createElement('div');
    line.append(fx.length ? '↩ The original is kept as “' + d.kept_original + '”.' : '↩ Replaced by a fix; the original is kept as “' + d.kept_original + '”.');
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'lb-restore-btn';
    b.textContent = 'Restore the original';
    b.addEventListener('click', e => {
      e.stopPropagation();
      armedClick(b, 'Click again to restore the original', async () => {
        const at = lbIndex;
        try { await restoreOriginal(r.id); if ($('#lightbox').open) openLightbox(at); } catch (err) { toast(err.message, 'err'); }
      });
    });
    line.appendChild(b);
    el.appendChild(line);
  }
}

// A button that asks first: the first click turns it red and says what will happen (8 seconds),
// the second does it. (Replace and Restore the original work this way everywhere.)
function armedClick(btn, armedText, fn) {
  if (!btn.classList.contains('confirm-armed')) {
    btn.dataset.label = btn.textContent;
    btn.classList.add('confirm-armed');
    btn.textContent = armedText;
    clearTimeout(btn._armTimer);
    btn._armTimer = setTimeout(() => { btn.classList.remove('confirm-armed'); btn.textContent = btn.dataset.label; }, 8000);
    return;
  }
  clearTimeout(btn._armTimer);
  btn.classList.remove('confirm-armed');
  btn.textContent = btn.dataset.label;
  fn();
}
// Restore the original (lib/Restore.php): the kept original goes back in the photo's place; the
// version that had replaced it is kept beside it.
async function restoreOriginal(id) {
  const res = await api('restore_original', { body: { id } });
  const at = lastResults.findIndex(x => x.id === id);
  if (at >= 0) lastResults[at] = Object.assign({}, lastResults[at], res.image, { _kept: null });
  fetch('thumb.php?id=' + encodeURIComponent(id), { cache: 'reload' }).catch(() => {});
  fetch('file.php?id=' + encodeURIComponent(id), { cache: 'reload' }).catch(() => {});
  if (document.querySelector('.card[data-id="' + id + '"]')) renderResults(lastResults);
  if (res.stats) setStats(res.stats);
  toast(`Restored the original of “${String(res.image.path || '').split('/').pop()}”. The version that had replaced it is kept as “${res.version}”.`, 'ok', 6000);
  return res;
}

async function openEditor() {
  if (lbIndex < 0) return;
  const r = lastResults[lbIndex];
  // Fetch fresh data so we have the latest (including text_in_image which isn't in search results)
  let full = r;
  try { full = await api('image_info', { qs: 'id=' + encodeURIComponent(r.id) }); } catch (e) {}
  $('#editDesc').value = full.description || '';
  $('#editTags').value = full.tags || '';
  $('#editFaces').value = full.faces || '';
  $('#editText').value = full.text_in_image || '';
  $('#lbManualBadge').style.display = full.description_manual ? '' : 'none';
  $('#lbResetManual').style.display = full.description_manual ? '' : 'none';
  $('#lbEditor').classList.add('open');
  setTimeout(() => $('#editDesc').focus(), 50);
}
function closeEditor() { $('#lbEditor').classList.remove('open'); }

async function saveEditor() {
  if (lbIndex < 0) return;
  const r = lastResults[lbIndex];
  const body = {
    id: r.id,
    description: $('#editDesc').value,
    tags: $('#editTags').value,
    faces: $('#editFaces').value,
    text_in_image: $('#editText').value,
  };
  try {
    const resp = await api('update_metadata', { body });
    if (resp.image) {
      // Update local cache so future navigation shows the new values
      Object.assign(r, {
        description: resp.image.description,
        tags: resp.image.tags,
        faces: resp.image.faces,
      });
      openLightbox(lbIndex);   // refresh display
    }
    toast('Saved — worker won\'t overwrite this one anymore');
    closeEditor();
  } catch (e) { toast(e.message, 'err'); }
}

async function resetManual() {
  if (lbIndex < 0) return;
  if (!confirm('Discard your manual edits and let the AI describe this photo again? It will be queued for re-indexing.')) return;
  const r = lastResults[lbIndex];
  try {
    await api('reset_manual', { qs: 'id=' + encodeURIComponent(r.id), body: {} });
    toast('Reset — photo queued for re-indexing');
    closeEditor();
  } catch (e) { toast(e.message, 'err'); }
}

async function deleteCurrentInLightbox() {
  if (lbIndex < 0) return;
  const r = lastResults[lbIndex];
  if (!r) return;
  if (!(await deleteAsk([r.id], r.path))) return;
  const idx = lbIndex;
  const res = await deletePhotos([r.id]);
  if (!res || !res.deleted) return;
  renderResults(lastResults);
  if (!lastResults.length) { $('#lightbox').close(); return; }
  openLightbox(Math.min(idx, lastResults.length - 1));
}

$('#lightbox').addEventListener('close', () => { lbSeq++; lbStatus(''); lbStopVideo(); });   // drop late image answers; stop a video
$('#lbEditBtn').addEventListener('click', openEditor);
$('#lbDelBtn').addEventListener('click', deleteCurrentInLightbox);
$('#lbCancel').addEventListener('click', closeEditor);
$('#lbSave').addEventListener('click', saveEditor);
$('#lbResetManual').addEventListener('click', resetManual);

function navLightbox(delta) {
  const next = lbIndex + delta;
  if (next >= 0 && next < lastResults.length) openLightbox(next);
}

$('#lightbox').addEventListener('click', e => {
  if (e.target.id === 'lightbox' || e.target.id === 'lbImg') $('#lightbox').close();
});
$('#lbClose').addEventListener('click', () => $('#lightbox').close());
$('#lbPrev').addEventListener('click', e => { e.stopPropagation(); navLightbox(-1); });
$('#lbNext').addEventListener('click', e => { e.stopPropagation(); navLightbox(1); });
document.addEventListener('keydown', e => {
  if (!$('#lightbox').open || $('#shareDlg').open) return;
  if (e.key === 'Escape' && $('#lbFacePop')) { e.preventDefault(); e.stopPropagation(); lbFacePopClose(); return; }
  // If the user is typing in an input/textarea (e.g. the editor), don't hijack keys.
  const t = e.target;
  if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.isContentEditable)) {
    // Allow Esc inside the editor to close it (not the whole lightbox)
    if (e.key === 'Escape' && $('#lbEditor').classList.contains('open')) {
      e.preventDefault();
      e.stopPropagation();
      closeEditor();
    }
    return;
  }
  if (e.key === 'ArrowLeft') { e.preventDefault(); navLightbox(-1); }
  else if (e.key === 'ArrowRight') { e.preventDefault(); navLightbox(1); }
  else if (e.key === 'i' || e.key === 'I') { e.preventDefault(); lbSetInfo($('#lightbox').classList.contains('no-meta')); }
  else if (e.key === 'p' || e.key === 'P') { e.preventDefault(); $('#lbSlideBtn').click(); }
  // Enter: full screen, as in most photo viewers (F is Faces). On a focused button it presses the button.
  else if (e.key === 'Enter' && !(t && /^(BUTTON|A|SELECT|SUMMARY)$/.test(t.tagName))) { e.preventDefault(); ssFull(); }
  else if (e.key === 'e' || e.key === 'E') { e.preventDefault(); openEditor(); }
  else if (e.key === ' ' && isVideoRow(lastResults[lbIndex])) {
    // Space plays and pauses a video (the browser does this only while its controls have focus).
    if (t !== $('#lbVideo')) { e.preventDefault(); const v = $('#lbVideo'); v.paused ? v.play().catch(() => {}) : v.pause(); }
  }
  else if (e.key === 'r' && !isVideoRow(lastResults[lbIndex])) { e.preventDefault(); lbRotate('cw'); }
  else if (e.key === 'R' && !isVideoRow(lastResults[lbIndex])) { e.preventDefault(); lbRotate('ccw'); }
  else if ((e.key === 'm' || e.key === 'M') && !e.ctrlKey && !e.metaKey && !e.altKey && !isVideoRow(lastResults[lbIndex])) { e.preventDefault(); lbRotate('flip'); }
  else if (e.key === 'Delete') { e.preventDefault(); deleteCurrentInLightbox(); }
  else if ((e.key === 'f' || e.key === 'F') && !e.ctrlKey && !e.metaKey && !e.altKey && !isVideoRow(lastResults[lbIndex])) { e.preventDefault(); lbFacesToggle(); }
  else if ((e.key === 's' || e.key === 'S') && !e.ctrlKey && !e.metaKey && !e.altKey) { e.preventDefault(); lbShare(); }
});

// ==== Enhance: the preview is drawn here, the full-size photo is saved by lib/Enhance.php ====
const ENH_KEYS = ['brightness', 'contrast', 'warmth', 'tint', 'saturation', 'sharpen'];
const ENH_W = [0.299, 0.587, 0.114];
// src: the preview's own pixels; healed: src with the spots removed (src itself when there are
// none); blur: healed's blur for the sharpening, made when needed. view: the window of the photo
// the frame shows (the crop, or all of it while cropping). mode: '', 'crop' or 'spots'.
const enh = { id: null, data: null, params: null, src: null, healed: null, blur: null, out: null, ctx: null, w: 0, h: 0, raf: 0, armed: 0, saving: false,
              view: { x: 0, y: 0, w: 1, h: 1 }, mode: '', hist: [], drag: null, cursor: null };

/* enhKnobs, enhGains, enhCurves and enhTables mirror Enhance::knobs, ::gains, ::curves and
   ::tables in lib/Enhance.php, operation for operation, so the preview computes exactly what the
   full-size save computes. Change one, change the other. */
function enhKnobs(p) {
  const b = p.brightness / 100;
  return { k: Math.pow(2, 2.5 * b) - 1, c: p.contrast / 100 * 0.8, T: p.warmth / 100 * 0.4,
           N: p.tint / 100 * 0.3, s: 1 + p.saturation / 100, a: p.sharpen / 100 };
}
function enhGains(T, N) {
  const g = [Math.exp(T), Math.exp(-N), Math.exp(-T)];
  const n = ENH_W[0] * g[0] + ENH_W[1] * g[1] + ENH_W[2] * g[2];
  return [g[0] / n, g[1] / n, g[2] / n];
}
function enhCurves(p) {
  const q = enhKnobs(p), g = enhGains(q.T, q.N);
  const lo = p.levels ? p.levels.lo : 0, hi = p.levels ? p.levels.hi : 1, span = hi - lo;
  const L = [new Float64Array(256), new Float64Array(256), new Float64Array(256)];
  for (let ch = 0; ch < 3; ch++) {
    for (let v = 0; v < 256; v++) {
      let x = (g[ch] * v / 255 - lo) / span;
      x = x < 0 ? 0 : (x > 1 ? 1 : x);
      if (q.k !== 0) x = (1 + q.k) * x / (1 + q.k * x);
      if (q.c !== 0) x = x + q.c * (2 * x - 1) * x * (1 - x);
      L[ch][v] = 255 * x;
    }
  }
  return L;
}
function enhTables(p) {
  const L = enhCurves(p), q = enhKnobs(p), s = q.s, a = q.a;
  const T = [[], [], []], U = [];
  for (let c = 0; c < 3; c++) {
    for (let k = 0; k < 3; k++) {
      const m = (c === k ? s : 0) + (1 - s) * ENH_W[k] + a * ENH_W[k];
      const t = new Int32Array(256);
      for (let v = 0; v < 256; v++) t[v] = Math.floor(64 * m * L[k][v] + 0.5);
      T[c][k] = t;
    }
  }
  for (let k = 0; k < 3; k++) {
    const m = a * ENH_W[k], u = new Int32Array(256);
    for (let v = 0; v < 256; v++) u[v] = Math.floor(64 * m * L[k][v] + 0.5);
    U[k] = u;
  }
  return [T, U];
}
/* GD's IMG_FILTER_GAUSSIAN_BLUR: [1 2 1; 2 4 2; 1 2 1] / 16, edge pixels repeated, truncated. */
function enhGauss(src, w, h) {
  const out = new Uint8ClampedArray(src.length);
  for (let y = 0; y < h; y++) {
    const rowU = Math.max(y - 1, 0) * w, rowC = y * w, rowD = Math.min(y + 1, h - 1) * w;
    for (let x = 0; x < w; x++) {
      const xl = Math.max(x - 1, 0), xr = Math.min(x + 1, w - 1);
      const a = (rowU + xl) * 4, b = (rowU + x) * 4, c = (rowU + xr) * 4;
      const d = (rowC + xl) * 4, e = (rowC + x) * 4, f = (rowC + xr) * 4;
      const g = (rowD + xl) * 4, h2 = (rowD + x) * 4, i = (rowD + xr) * 4;
      for (let ch = 0; ch < 3; ch++) {
        out[e + ch] = (src[a + ch] + 2 * src[b + ch] + src[c + ch] + 2 * src[d + ch] + 4 * src[e + ch]
          + 2 * src[f + ch] + src[g + ch] + 2 * src[h2 + ch] + src[i + ch]) >> 4;
      }
      out[e + 3] = 255;
    }
  }
  return out;
}
function enhRender() {
  enh.raf = 0;
  if (!enh.src || !enh.params) return;
  const [T, U] = enhTables(enh.params);
  const src = enh.healed || enh.src, out = enh.out.data, n = src.length;
  const r0 = T[0][0], r1 = T[0][1], r2 = T[0][2], g0 = T[1][0], g1 = T[1][1], g2 = T[1][2], b0 = T[2][0], b1 = T[2][1], b2 = T[2][2];
  if (enh.params.sharpen > 0) {
    if (!enh.blur) enh.blur = enhGauss(src, enh.w, enh.h);
    const bl = enh.blur, u0 = U[0], u1 = U[1], u2 = U[2];
    for (let i = 0; i < n; i += 4) {
      const r = src[i], g = src[i + 1], b = src[i + 2];
      const d = u0[bl[i]] + u1[bl[i + 1]] + u2[bl[i + 2]];
      out[i] = (r0[r] + r1[g] + r2[b] - d + 32) >> 6;
      out[i + 1] = (g0[r] + g1[g] + g2[b] - d + 32) >> 6;
      out[i + 2] = (b0[r] + b1[g] + b2[b] - d + 32) >> 6;
      out[i + 3] = 255;
    }
  } else {
    for (let i = 0; i < n; i += 4) {
      const r = src[i], g = src[i + 1], b = src[i + 2];
      out[i] = (r0[r] + r1[g] + r2[b] + 32) >> 6;
      out[i + 1] = (g0[r] + g1[g] + g2[b] + 32) >> 6;
      out[i + 2] = (b0[r] + b1[g] + b2[b] + 32) >> 6;
      out[i + 3] = 255;
    }
  }
  enh.ctx.putImageData(enh.out, 0, 0);
}
function enhSchedule() { if (!enh.raf) enh.raf = requestAnimationFrame(enhRender); }
function enhP3() {
  try {
    const c = document.createElement('canvas').getContext('2d', { colorSpace: 'display-p3' });
    return !!(c && c.getContextAttributes && c.getContextAttributes().colorSpace === 'display-p3');
  } catch (e) { return false; }
}
function enhIsNeutral(p) { return !p || (!p.levels && ENH_KEYS.every(k => p[k] === 0) && !p.crop && !(p.spots && p.spots.length)); }
function enhFmt(key, v) { return key === 'sharpen' || v <= 0 ? String(v) : '+' + v; }
function enhBusy(text) { const b = $('#enhBusy'); b.textContent = text; b.classList.toggle('show', !!text); }
function enhStatus(text, isErr) { const s = $('#enhStatus'); s.textContent = text; s.classList.toggle('err', !!isErr); }
function enhSetControls(on) {
  $$('#enhanceDlg .enh-panel input, #enhanceDlg .enh-panel button, #enhanceDlg .enh-panel select').forEach(el => {
    if (el.id === 'enhClose') return;
    el.disabled = !on;
  });
  if (on) { enhSaveState(); enhInfo(); }
}
// Two buttons, as in Fix blur / Enlarge: "Save as a copy", and "Replace the original", whose
// first click turns it red ("Confirm: replace the original") for 8 seconds.
function enhSaveState() {
  const btn = $('#enhSave'), rb = $('#enhReplaceBtn'), hint = $('#enhSaveHint'), d = enh.data;
  const none = enhIsNeutral(enh.params);
  btn.disabled = none || enh.saving || !d;
  rb.disabled = none || enh.saving || !d || !d.can_replace;
  rb.title = d && !d.can_replace ? 'Replacing works for JPEG and PNG photos only. Save as a copy instead.' : '';
  rb.classList.toggle('confirm-armed', !!enh.armed);
  rb.textContent = enh.armed ? 'Confirm: replace the original' : 'Replace the original';
  hint.classList.toggle('warn', !!enh.armed);
  hint.textContent = none ? 'No changes to save.' : enh.armed
    ? 'Click the red button within 8 seconds to replace “' + (d ? d.name : '') + '”: the enhanced photo takes its name, date, place, description and people, and the original is kept as “Originals\\' + (d ? d.name : '') + '” in the photo\'s folder.'
    : '“Save as a copy” saves “' + (d ? d.copy_name : '') + '” next to the original, with the same date, place, description and people; the original is not changed.';
}
function enhArm(on) {
  clearTimeout(enh.armTimer);
  enh.armed = on ? Date.now() : 0;
  if (on) enh.armTimer = setTimeout(() => { enh.armed = 0; enhSaveState(); }, 8000);
  enhSaveState();
}
function enhSetParams(p) {
  const spotsBefore = enh.params ? JSON.stringify(enh.params.spots || []) : '';
  enh.params = JSON.parse(JSON.stringify(p));
  if (!('crop' in enh.params)) enh.params.crop = null;
  if (!Array.isArray(enh.params.spots)) enh.params.spots = [];
  ENH_KEYS.forEach(k => {
    const el = $('#enh_' + k);
    el.value = enh.params[k];
    $('#enh_' + k + '_out').textContent = enhFmt(k, enh.params[k]);
  });
  if (JSON.stringify(enh.params.spots) !== spotsBefore) enhRebuildHealed();
  enhArm(false);
  enhApplyView();
  enhSchedule();
}
function enhSplit(v) {
  v = Math.max(0, Math.min(100, Math.round(v)));
  const f = $('#enhFrame'), vw = enh.view;
  f.style.setProperty('--split', v + '%');
  // The canvas is the whole photo: the split, as a share of ITS width.
  f.style.setProperty('--clip', ((vw.x + v / 100 * vw.w) * 100) + '%');
  $('#enhSplit').value = v;
  $('#enhSplitOut').textContent = v + '%';
}
function enhLayout() {
  if (!enh.data) return;
  const stage = $('#enhStage'), cs = getComputedStyle(stage);
  const aw = stage.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight);
  const ah = stage.clientHeight - parseFloat(cs.paddingTop) - parseFloat(cs.paddingBottom);
  const w = enh.data.preview.width * enh.view.w, h = enh.data.preview.height * enh.view.h;
  const scale = Math.max(0.05, Math.min(aw / w, ah / h, 3));
  const f = $('#enhFrame');
  f.style.width = Math.floor(w * scale) + 'px';
  f.style.height = Math.floor(h * scale) + 'px';
}

// ---- Crop and spots (1.0.42). Both are kept as 0..1 of the photo as shown; lib/Enhance.php
// applies them to the full-size photo (Enhance::healAll, ::cropRect) before the colour. ----

/** The window of the photo the frame shows: everything while cropping, else the crop. */
function enhApplyView() {
  const c = enh.params && enh.params.crop;
  enh.view = enh.mode === 'crop' || !c ? { x: 0, y: 0, w: 1, h: 1 } : { x: c.x, y: c.y, w: c.w, h: c.h };
  const v = enh.view, el = $('#enhView');
  el.style.width = (100 / v.w) + '%';
  el.style.height = (100 / v.h) + '%';
  el.style.left = (-v.x / v.w * 100) + '%';
  el.style.top = (-v.y / v.h * 100) + '%';
  enhLayout();
  enhSplit(+$('#enhSplit').value);
  enhDrawCrop();
  enhDrawSpots();
  enhInfo();
}
function enhInfo() {
  const d = enh.data, p = enh.params;
  if (!d || !p) return;
  $('#enhCropInfo').textContent = p.crop ? Math.round(p.crop.w * d.width) + ' × ' + Math.round(p.crop.h * d.height) + ' px' : 'Not cropped';
  const n = p.spots.length;
  $('#enhSpotInfo').textContent = n ? n + (n === 1 ? ' spot removed' : ' spots removed') : 'None removed';
  $('#enhSpotSizeOut').textContent = Math.max(1, Math.round(enhSpotR() * d.width)) + ' px';
  $('#enhSpotUndo').disabled = !enh.hist.length || enh.saving;
  $('#enhSpotClear').disabled = !n || enh.saving;
  $('#enhCropReset').disabled = !p.crop || enh.saving;
  $('#enhCropFind').disabled = enh.saving;
}
/** Leave or enter a mode ('crop', 'spots'); the same one again leaves it. */
function enhSetMode(m) {
  const next = enh.mode === m ? '' : m;
  if (enh.mode === 'crop' && next !== 'crop' && enh.params && enh.params.crop) {
    const c = enh.params.crop;   // a crop that keeps everything is no crop
    if (c.x < 0.0005 && c.y < 0.0005 && c.w > 0.999 && c.h > 0.999) enh.params.crop = null;
  }
  enh.mode = next;
  const f = $('#enhFrame');
  f.classList.toggle('mode-crop', enh.mode === 'crop');
  f.classList.toggle('mode-spots', enh.mode === 'spots');
  $('#enhCropBtn').setAttribute('aria-pressed', String(enh.mode === 'crop'));
  $('#enhCropBtn').textContent = enh.mode === 'crop' ? 'Done cropping' : 'Crop';
  $('#enhSpotBtn').setAttribute('aria-pressed', String(enh.mode === 'spots'));
  $('#enhSpotBtn').textContent = enh.mode === 'spots' ? 'Done removing spots' : 'Remove spots';
  enh.cursor = null;
  enhApplyView();
  enhSaveState();
}
function enhDrawCrop() {
  const box = $('#enhCropBox');
  box.hidden = enh.mode !== 'crop';
  if (box.hidden) return;
  const c = enh.params.crop || { x: 0, y: 0, w: 1, h: 1 };
  Object.assign(box.style, { left: c.x * 100 + '%', top: c.y * 100 + '%', width: c.w * 100 + '%', height: c.h * 100 + '%' });
}
/** The crop's shape as width/height in 0..1 units of the photo, or 0 for any shape. */
function enhAspect() {
  const v = $('#enhAspect').value, d = enh.data;
  if (!v || !d) return 0;
  const px = v === 'orig' ? d.width / d.height : +v;   // width/height in pixels
  return px * d.height / d.width;
}
/** The crop being dragged: a handle (nw..w), the whole box (move), or a new box from where the
 *  drag started (new). The opposite corner or edge stays put; with a shape, it is kept. */
function enhCropDragTo(dr, pt) {
  const o = dr.orig, cl = (v, a, b) => Math.max(a, Math.min(b, v)), MIN = 0.02;
  if (dr.h === 'move') {
    return { x: cl(o.x + pt.u - dr.start.u, 0, 1 - o.w), y: cl(o.y + pt.v - dr.start.v, 0, 1 - o.h), w: o.w, h: o.h };
  }
  const u = cl(pt.u, 0, 1), v = cl(pt.v, 0, 1);
  let sx, sy, ax, ay;
  if (dr.h === 'new') {
    ax = cl(dr.start.u, 0, 1); ay = cl(dr.start.v, 0, 1);
    sx = u >= ax ? 1 : -1; sy = v >= ay ? 1 : -1;
  } else {
    sx = dr.h.includes('e') ? 1 : dr.h.includes('w') ? -1 : 0;
    sy = dr.h.includes('s') ? 1 : dr.h.includes('n') ? -1 : 0;
    ax = sx > 0 ? o.x : sx < 0 ? o.x + o.w : o.x + o.w / 2;
    ay = sy > 0 ? o.y : sy < 0 ? o.y + o.h : o.y + o.h / 2;
  }
  let w = sx ? Math.max(MIN, Math.abs(u - ax)) : o.w;
  let h = sy ? Math.max(MIN, Math.abs(v - ay)) : o.h;
  const a = enhAspect();
  if (a) {
    if (sx && sy) { w = Math.max(w, h * a); h = w / a; }
    else if (sx) h = w / a;
    else w = h * a;
  }
  const availW = sx > 0 ? 1 - ax : sx < 0 ? ax : 2 * Math.min(ax, 1 - ax);
  const availH = sy > 0 ? 1 - ay : sy < 0 ? ay : 2 * Math.min(ay, 1 - ay);
  if (a) { const s = Math.min(1, availW / w, availH / h); w *= s; h *= s; }
  else { w = Math.min(w, availW); h = Math.min(h, availH); }
  return { x: sx > 0 ? ax : sx < 0 ? ax - w : ax - w / 2, y: sy > 0 ? ay : sy < 0 ? ay - h : ay - h / 2, w, h };
}
/** The crop made the chosen shape: the largest box of that shape inside it, same centre. */
function enhCropToAspect() {
  const a = enhAspect();
  if (!a || !enh.params) return;
  const c = enh.params.crop || { x: 0, y: 0, w: 1, h: 1 };
  let w = c.w, h = c.h;
  if (w / h > a) w = h * a; else h = w / a;
  enh.params.crop = { x: c.x + (c.w - w) / 2, y: c.y + (c.h - h) / 2, w, h };
}

/* Spots. enhHealSpot mirrors Enhance::healSpot in lib/Enhance.php, operation for operation: the
   disc of radius r at (cx, cy) becomes the disc (dx, dy) away, plus a plane fitted to the
   difference on the ring just outside, feathered at the edge. Pixel x covers x..x+1. */
function enhRingFit(buf, W, H, cx, cy, r, dx, dy, wantResidual) {
  const R = Math.max(1, r), Ro = R + Math.max(2, R * 0.35);
  const x0 = Math.max(0, Math.floor(cx - Ro)), x1 = Math.min(W - 1, Math.ceil(cx + Ro));
  const y0 = Math.max(0, Math.floor(cy - Ro)), y1 = Math.min(H - 1, Math.ceil(cy + Ro));
  let n = 0, su = 0, sv = 0, suu = 0, svv = 0, suv = 0;
  const sd = [0, 0, 0], sud = [0, 0, 0], svd = [0, 0, 0], inner = [], ring = [];
  for (let y = y0; y <= y1; y++) {
    const v = (y + 0.5 - cy) / R, qy = Math.min(H - 1, Math.max(0, y + dy));
    for (let x = x0; x <= x1; x++) {
      const u = (x + 0.5 - cx) / R, d = Math.sqrt(u * u + v * v) * R;
      if (d >= Ro) continue;
      const t = (y * W + x) * 4, s = (qy * W + Math.min(W - 1, Math.max(0, x + dx))) * 4;
      if (d >= R) {
        n++; su += u; sv += v; suu += u * u; svv += v * v; suv += u * v;
        for (let c = 0; c < 3; c++) { const D = buf[t + c] - buf[s + c]; sd[c] += D; sud[c] += u * D; svd[c] += v * D; }
        if (wantResidual) ring.push(u, v, t, s);
      } else {
        inner.push(t, s, u, v, d);
      }
    }
  }
  const A = [0, 0, 0], B = [0, 0, 0], C = [0, 0, 0];
  const det = n * (suu * svv - suv * suv) - su * (su * svv - suv * sv) + sv * (su * suv - suu * sv);
  for (let c = 0; c < 3; c++) {
    if (n === 0) continue;
    if (Math.abs(det) < 1e-6) { A[c] = sd[c] / n; continue; }
    A[c] = (sd[c] * (suu * svv - suv * suv) - su * (sud[c] * svv - suv * svd[c]) + sv * (sud[c] * suv - suu * svd[c])) / det;
    B[c] = (n * (sud[c] * svv - suv * svd[c]) - sd[c] * (su * svv - suv * sv) + sv * (su * svd[c] - sud[c] * sv)) / det;
    C[c] = (n * (suu * svd[c] - sud[c] * suv) - su * (su * svd[c] - sud[c] * sv) + sd[c] * (su * suv - suu * sv)) / det;
  }
  return { R, n, A, B, C, inner, ring };
}
function enhHealSpot(buf, W, H, cx, cy, r, dx, dy) {
  const f = enhRingFit(buf, W, H, cx, cy, r, dx, dy, false), R = f.R, F = Math.max(1, R * 0.25), q = f.inner;
  const vals = new Float64Array(q.length / 5 * 3);
  // Every value first, then the writes (as the PHP side reads each pixel before writing any).
  for (let i = 0, k = 0; i < q.length; i += 5, k += 3) {
    const t = q[i], s = q[i + 1], u = q[i + 2], v = q[i + 3], a = Math.min(1, (R - q[i + 4]) / F);
    for (let c = 0; c < 3; c++) {
      const tv = buf[t + c], heal = buf[s + c] + f.A[c] + f.B[c] * u + f.C[c] * v;
      vals[k + c] = Math.floor(tv + a * (heal - tv) + 0.5);
    }
  }
  for (let i = 0, k = 0; i < q.length; i += 5, k += 3) {
    const t = q[i];
    for (let c = 0; c < 3; c++) buf[t + c] = vals[k + c];   // Uint8ClampedArray clamps to 0..255
  }
}
/** Where to take a spot's cover from: of 48 places around it (inside the photo, clear of other
 *  spots), the one whose surroundings match best once the plane is fitted, and whose own inside
 *  is no busier than the spot's surroundings (so no other speck is copied in). */
function enhPickSource(buf, W, H, cx, cy, r, avoid) {
  const R = Math.max(1, r), Ro = R + Math.max(2, R * 0.35);
  let best = null;
  const lum = i => 0.299 * buf[i] + 0.587 * buf[i + 1] + 0.114 * buf[i + 2];
  for (const dist of [2.2 * R + 3, 3 * R + 4, 4.5 * R + 6]) {
    for (let k = 0; k < 16; k++) {
      const dx = Math.round(Math.cos(k * Math.PI / 8) * dist), dy = Math.round(Math.sin(k * Math.PI / 8) * dist);
      const sx = cx + dx, sy = cy + dy;
      if (sx - Ro < 0 || sy - Ro < 0 || sx + Ro > W || sy + Ro > H) continue;
      if (avoid.some(a => Math.hypot(a.x - sx, a.y - sy) < a.r + R + 1)) continue;
      const f = enhRingFit(buf, W, H, cx, cy, R, dx, dy, true);
      if (!f.n) continue;
      let res = 0, tm = 0, tq = 0;
      for (let i = 0; i < f.ring.length; i += 4) {
        const u = f.ring[i], v = f.ring[i + 1], t = f.ring[i + 2], s = f.ring[i + 3];
        for (let c = 0; c < 3; c++) { const e = buf[t + c] - buf[s + c] - (f.A[c] + f.B[c] * u + f.C[c] * v); res += e * e; }
        const l = lum(t); tm += l; tq += l * l;
      }
      res /= 3 * f.n;
      const ringVar = Math.max(0, tq / f.n - (tm / f.n) ** 2);
      let im = 0, iq = 0, ni = 0;
      for (let i = 0; i < f.inner.length; i += 5) { const l = lum(f.inner[i + 1]); im += l; iq += l * l; ni++; }
      const innerVar = ni ? Math.max(0, iq / ni - (im / ni) ** 2) : 0;
      const score = res + Math.max(0, innerVar - 2 * ringVar - 4) + 0.01 * dist;
      if (!best || score < best.score) best = { dx, dy, score };
    }
  }
  if (best) return best;
  // Nowhere clear (a big spot in a corner): towards the middle of the photo.
  const ang = Math.atan2(H / 2 - cy, W / 2 - cx), dist = 2.2 * R + 3;
  return { dx: Math.round(Math.cos(ang) * dist), dy: Math.round(Math.sin(ang) * dist) };
}
function enhSpotR() { return +$('#enhSpotSize').value / 2000; }
function enhRebuildHealed() {
  if (!enh.src) return;
  const spots = enh.params ? enh.params.spots : [];
  if (!spots.length) enh.healed = enh.src;
  else {
    const b = new Uint8ClampedArray(enh.src), W = enh.w, H = enh.h;
    for (const s of spots) enhHealSpot(b, W, H, s.x * W, s.y * H, s.r * W, Math.floor((s.sx - s.x) * W + 0.5), Math.floor((s.sy - s.y) * H + 0.5));
    enh.healed = b;
  }
  enh.blur = null;
}
/** A spot at (px, py) (preview pixels), radius r (preview pixels), its cover picked. */
function enhNewSpot(px, py, r, avoid) {
  const W = enh.w, H = enh.h;
  const s = enhPickSource(enh.healed || enh.src, W, H, px, py, r, avoid);
  return { x: px / W, y: py / H, r: r / W, sx: (px + s.dx) / W, sy: (py + s.dy) / H };
}
function enhSpotsChanged(prev) {
  enh.hist.push(prev);
  if (enh.hist.length > 50) enh.hist.shift();
  enhRebuildHealed();
  enhArm(false);
  enhDrawSpots();
  enhInfo();
  enhSchedule();
}
function enhDrawSpots() {
  const svg = $('#enhSpots'), off = enh.mode !== 'spots' || !enh.data;
  svg.toggleAttribute('hidden', off);   // an <svg> has no .hidden property (HTML elements only)
  if (off) return;
  const W = enh.w, H = enh.h;
  svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H);
  let s = '';
  const circ = (x, y, r, cls) => '<circle class="' + cls + '" cx="' + x.toFixed(1) + '" cy="' + y.toFixed(1) + '" r="' + Math.max(1, r).toFixed(1) + '"/>';
  for (const p of enh.params.spots) s += circ(p.x * W, p.y * H, p.r * W, 'halo') + circ(p.x * W, p.y * H, p.r * W, 'ring');
  if (enh.cursor) s += circ(enh.cursor.u * W, enh.cursor.v * H, enhSpotR() * W, 'halo') + circ(enh.cursor.u * W, enh.cursor.v * H, enhSpotR() * W, 'cursor');
  svg.innerHTML = s;
}
/** Remove spots: a click on a circle puts that spot back, anywhere else covers a new one. */
function enhSpotClick(pt) {
  const W = enh.w, H = enh.h, spots = enh.params.spots, prev = JSON.parse(JSON.stringify(spots));
  const fr = $('#enhFrame').getBoundingClientRect();
  const minHit = 5 / (fr.width / enh.view.w);   // 5 screen pixels, as a share of the photo's width
  for (let i = spots.length - 1; i >= 0; i--) {
    const s = spots[i];
    if (Math.hypot((s.x - pt.u) * W, (s.y - pt.v) * H) <= Math.max(s.r, minHit) * W) {
      spots.splice(i, 1);
      enhSpotsChanged(prev);
      enhStatus('Spot put back.');
      return;
    }
  }
  const r = enhSpotR() * W;
  spots.push(enhNewSpot(pt.u * W, pt.v * H, r, spots.map(s => ({ x: s.x * W, y: s.y * H, r: s.r * W }))));
  enhSpotsChanged(prev);
  enhStatus('Spot covered. Click it again to put it back.');
}
/* Find dust: small specks that stand out from a smooth neighbourhood (sky, walls, plain
   backgrounds) in the part of the photo the crop keeps, away from faces. Found on the preview;
   each becomes a spot like a clicked one, so the circles can be checked and clicked away. */
function enhBox(a, W, H, r) {
  const tmp = new Float32Array(W * H), out = new Float32Array(W * H), k = 2 * r + 1;
  for (let y = 0; y < H; y++) {
    const o = y * W;
    let s = 0;
    for (let x = -r; x <= r; x++) s += a[o + Math.min(W - 1, Math.max(0, x))];
    for (let x = 0; x < W; x++) {
      tmp[o + x] = s / k;
      s += a[o + Math.min(W - 1, x + r + 1)] - a[o + Math.max(0, x - r)];
    }
  }
  for (let x = 0; x < W; x++) {
    let s = 0;
    for (let y = -r; y <= r; y++) s += tmp[Math.min(H - 1, Math.max(0, y)) * W + x];
    for (let y = 0; y < H; y++) {
      out[y * W + x] = s / k;
      s += tmp[Math.min(H - 1, y + r + 1) * W + x] - tmp[Math.max(0, y - r) * W + x];
    }
  }
  return out;
}
function enhFindDust() {
  const W = enh.w, H = enh.h, N = W * H, buf = enh.healed || enh.src, p = enh.params;
  const Y = new Float32Array(N);
  for (let i = 0, j = 0; i < N; i++, j += 4) Y[i] = 0.299 * buf[j] + 0.587 * buf[j + 1] + 0.114 * buf[j + 2];
  const bg = enhBox(enhBox(Y, W, H, 4), W, H, 4);
  const dev = new Float32Array(N), capped = new Float32Array(N);
  for (let i = 0; i < N; i++) { dev[i] = Math.abs(Y[i] - bg[i]); capped[i] = Math.min(dev[i], 12); }
  const tex = enhBox(capped, W, H, 8);
  const c = p.crop || { x: 0, y: 0, w: 1, h: 1 };
  const X0 = Math.ceil(c.x * W) + 3, X1 = Math.floor((c.x + c.w) * W) - 4, Y0 = Math.ceil(c.y * H) + 3, Y1 = Math.floor((c.y + c.h) * H) - 4;
  const faces = (enh.data.faces || []).map(f => [(f[0] - f[2] * 0.15) * W, (f[1] - f[3] * 0.15) * H, (f[0] + f[2] * 1.15) * W, (f[1] + f[3] * 1.15) * H]);
  const cand = new Uint8Array(N);
  for (let y = Y0; y <= Y1; y++) for (let x = X0; x <= X1; x++) {
    const i = y * W + x;
    if (dev[i] > Math.max(15, 4 * tex[i])) cand[i] = 1;
  }
  const maxD = Math.max(6, Math.round(0.008 * Math.max(W, H)));
  const avoid = p.spots.map(s => ({ x: s.x * W, y: s.y * H, r: s.r * W }));
  const found = [];
  const stack = [];
  for (let y = Y0; y <= Y1; y++) for (let x = X0; x <= X1; x++) {
    const i0 = y * W + x;
    if (cand[i0] !== 1) continue;
    cand[i0] = 2;
    stack.length = 0; stack.push(i0);
    let n = 0, mnx = x, mxx = x, mny = y, mxy = y, big = false;
    while (stack.length) {
      const i = stack.pop(), py = (i / W) | 0, px = i - py * W;
      n++;
      if (px < mnx) mnx = px; if (px > mxx) mxx = px; if (py < mny) mny = py; if (py > mxy) mxy = py;
      if (mxx - mnx > maxD || mxy - mny > maxD) big = true;
      for (let dy = -1; dy <= 1; dy++) for (let dx = -1; dx <= 1; dx++) {
        const qx = px + dx, qy = py + dy;
        if (qx < X0 || qx > X1 || qy < Y0 || qy > Y1) continue;
        const q = qy * W + qx;
        if (cand[q] === 1) { cand[q] = 2; stack.push(q); }
      }
    }
    if (big) continue;
    const cx = (mnx + mxx + 1) / 2, cy = (mny + mxy + 1) / 2, r = Math.max(1.5, Math.max(mxx - mnx + 1, mxy - mny + 1) / 2 + 1.5);
    if (faces.some(f => cx >= f[0] && cx <= f[2] && cy >= f[1] && cy <= f[3])) continue;
    if (avoid.some(a => Math.hypot(a.x - cx, a.y - cy) < a.r + r)) continue;
    // The neighbourhood must be smooth (not an eye's catch-light, a button, a pebble).
    let s1 = 0, s2 = 0, m = 0;
    const r1 = r + 2, r2 = r + 5;
    for (let yy = Math.max(0, Math.floor(cy - r2)); yy <= Math.min(H - 1, Math.ceil(cy + r2)); yy++) {
      for (let xx = Math.max(0, Math.floor(cx - r2)); xx <= Math.min(W - 1, Math.ceil(cx + r2)); xx++) {
        const d = Math.hypot(xx + 0.5 - cx, yy + 0.5 - cy);
        if (d < r1 || d > r2) continue;
        const l = Y[yy * W + xx]; s1 += l; s2 += l * l; m++;
      }
    }
    if (!m || Math.sqrt(Math.max(0, s2 / m - (s1 / m) ** 2)) > 7) continue;
    found.push({ x: cx, y: cy, r });
    avoid.push({ x: cx, y: cy, r });
  }
  return found.map(f => enhNewSpot(f.x, f.y, f.r, avoid.filter(a => a.x !== f.x || a.y !== f.y)));
}

async function enhOpen() {
  if (lbIndex < 0 || !lastResults[lbIndex]) return;
  const r = lastResults[lbIndex];
  const dlg = $('#enhanceDlg');
  Object.assign(enh, { id: r.id, data: null, params: null, src: null, healed: null, blur: null, out: null, armed: 0,
                       view: { x: 0, y: 0, w: 1, h: 1 }, hist: [], drag: null, cursor: null });
  if (enh.mode) enhSetMode(enh.mode);   // leave crop / spots
  $('#enhAspect').value = '';
  $('#enhView').style.cssText = '';
  $('#enhName').textContent = String(r.path || '').split('/').pop();
  $('#enhRestoreBtn').hidden = !r._kept;
  $('#enhBefore').removeAttribute('src');
  $('#enhFrame').style.width = $('#enhFrame').style.height = '0px';
  $('#enhToggle').setAttribute('aria-pressed', 'false');
  $('#enhToggle').textContent = 'Show original';
  $('#enhFrame').classList.remove('show-before');

  enhSplit(50);
  enhStatus('');
  enhBusy('Preparing the preview…');
  enhSetControls(false);
  if (!dlg.open) dlg.showModal();
  let d;
  try {
    d = await api('enhance_open', { qs: 'id=' + encodeURIComponent(r.id) });
  } catch (e) {
    enhBusy('');
    enhStatus(e.message, true);
    return;
  }
  if (enh.id !== r.id || !dlg.open) return;
  const img = $('#enhBefore');
  img.src = d.preview.src;
  try { await img.decode(); } catch (e) { enhBusy(''); enhStatus('Could not show the preview.', true); return; }
  if (enh.id !== r.id || !dlg.open) return;
  // Draw in the photo's own colour space (wide-gamut phone photos are Display P3), so the
  // numbers the preview works on are the numbers the saved file has.
  const w = d.preview.width, h = d.preview.height;
  const space = d.preview.color !== 'srgb' && enhP3() ? 'display-p3' : 'srgb';
  const old = $('#enhAfter'), cv = document.createElement('canvas');
  cv.id = 'enhAfter';
  cv.setAttribute('role', 'img');
  cv.setAttribute('aria-label', old.getAttribute('aria-label'));
  cv.width = w;
  cv.height = h;
  old.replaceWith(cv);
  const ctx = cv.getContext('2d', { colorSpace: space, willReadFrequently: true });
  ctx.drawImage(img, 0, 0, w, h);
  enh.src = ctx.getImageData(0, 0, w, h, { colorSpace: space }).data;
  enh.healed = enh.src;
  enh.blur = null;   // made when the sharpening needs it
  enh.out = ctx.createImageData(w, h, { colorSpace: space });
  Object.assign(enh, { data: d, ctx, w, h });
  enhSetParams(d.auto);
  enhBusy('');
  enhSetControls(true);
  enhStatus(d.print ? 'Found the photo on the scanner bed and cropped to it; Auto colour is worked out from the photo alone. Adjust or save.'
    : enhIsNeutral(d.auto) ? 'Auto found nothing to change; use the sliders.' : 'Auto settings applied. Adjust them or save.');
  $('#enhAuto').focus();
}

function enhClose() { const dlg = $('#enhanceDlg'); if (dlg.open) dlg.close(); }

async function enhSave(mode) {
  if (!enh.params || enh.saving || !enh.data || enhIsNeutral(enh.params)) return;
  if (mode === 'replace' && !enh.armed) { enhArm(true); return; }
  if (enh.mode) enhSetMode(enh.mode);   // finish cropping / removing spots
  if (enhIsNeutral(enh.params)) return;
  enh.saving = true;
  enhArm(false);
  enhSetControls(false);
  enhBusy('Saving the full-size photo…');
  enhStatus('Saving. Large photos take a few seconds.');
  const id = enh.id;
  try {
    const res = await api('enhance_save', { body: { id, mode, params: enh.params } });
    const row = res.image;
    // Re-draw the grid only if this photo is in it (the Errors dialog shows photos in the lightbox too).
    const inGrid = !!document.querySelector('.card[data-id="' + id + '"]');
    if (mode === 'copy') {
      lastResults = lastResults.filter(x => x.id !== row.id);
      const at = lastResults.findIndex(x => x.id === id);
      lastResults.splice(at + 1, 0, row);
      if (inGrid) renderResults(lastResults);
      enh.saving = false;
      enhClose();
      openLightbox(lastResults.indexOf(row));
      toast('Saved “' + res.name + '” next to the original.');
    } else {
      const at = lastResults.findIndex(x => x.id === id);
      if (at >= 0) Object.assign(lastResults[at], row);
      // The thumbnail and photo URLs are unchanged: fetch them again so the browser's cache has the new picture.
      fetch('thumb.php?id=' + encodeURIComponent(id), { cache: 'reload' }).catch(() => {});
      fetch('file.php?id=' + encodeURIComponent(id), { cache: 'reload' }).catch(() => {});
      if (inGrid) renderResults(lastResults);
      enh.saving = false;
      enhClose();
      if (at >= 0) openLightbox(at);
      toast('Replaced “' + res.name + '”. The original is kept in the Originals folder as “' + (res.kept ? res.kept.path.split('/').pop() : res.name) + '”.');
    }
    if (res.stats) setStats(res.stats);
  } catch (e) {
    enhStatus(e.message, true);
  } finally {
    enh.saving = false;
    enhBusy('');
    if ($('#enhanceDlg').open) enhSetControls(true);
  }
}

$('#lbEnhBtn').addEventListener('click', e => { e.stopPropagation(); enhOpen(); });
$('#enhClose').addEventListener('click', enhClose);
$('#enhSave').addEventListener('click', () => enhSave('copy'));
$('#enhReplaceBtn').addEventListener('click', () => enhSave('replace'));
$('#enhRestoreBtn').addEventListener('click', () => {
  const b = $('#enhRestoreBtn');
  armedClick(b, 'Confirm: restore the original', async () => {
    b.disabled = true;
    try {
      const id = enh.id;
      await restoreOriginal(id);
      enhClose();
      const at = lastResults.findIndex(x => x.id === id);
      if (at >= 0 && $('#lightbox').open) openLightbox(at);
    } catch (e) { enhStatus(e.message, true); }
    b.disabled = false;
  });
});
// Auto: the colour (and, on a scan, the crop to the photo); the spots stay as they are.
$('#enhAuto').addEventListener('click', () => {
  if (!enh.data) return;
  enhSetParams(Object.assign({}, enh.data.auto, { spots: enh.params ? enh.params.spots : [] }));
  enhStatus('Auto settings applied.');
});
$('#enhReset').addEventListener('click', () => {
  if (!enh.data) return;
  if (enh.params && enh.params.spots.length) enh.hist.push(JSON.parse(JSON.stringify(enh.params.spots)));
  enhSetParams(enh.data.neutral);
  enhStatus('Reset: no changes.');
});
$('#enhCropBtn').addEventListener('click', () => { if (enh.data) enhSetMode('crop'); });
$('#enhCropFind').addEventListener('click', () => {
  if (!enh.data) return;
  if (!enh.data.print) { enhStatus('No scanner bed found around this photo. Use Crop to choose the part to keep.'); return; }
  enh.params.crop = Object.assign({}, enh.data.print);
  $('#enhAspect').value = '';
  enhArm(false);
  enhApplyView();
  enhStatus('Cropped to the photo on the scanner bed.');
});
$('#enhCropReset').addEventListener('click', () => {
  if (!enh.params) return;
  enh.params.crop = null;
  enhArm(false);
  enhApplyView();
  enhStatus('No crop: the whole photo is kept.');
});
$('#enhAspect').addEventListener('change', () => {
  if (!enh.params) return;
  enhCropToAspect();
  if (enh.mode !== 'crop' && enhAspect()) enhSetMode('crop'); else enhApplyView();
  enhArm(false);
});
$('#enhSpotBtn').addEventListener('click', () => { if (enh.data) enhSetMode('spots'); });
$('#enhDustBtn').addEventListener('click', () => {
  if (!enh.data) return;
  enhBusy('Looking for dust…');
  // Let the message show before the work.
  setTimeout(() => {
    const prev = JSON.parse(JSON.stringify(enh.params.spots));
    const found = enhFindDust();
    enhBusy('');
    if (!found.length) { enhStatus('No dust found in the smooth parts of the photo. Click any spot by hand with Remove spots.'); return; }
    enh.params.spots.push(...found);
    enhSpotsChanged(prev);
    if (enh.mode !== 'spots') enhSetMode('spots');
    enhStatus('Covered ' + found.length + (found.length === 1 ? ' speck' : ' specks') + ' of dust. Check the circles: click one to put it back, Undo to put them all back.');
  }, 30);
});
function enhSpotUndo() {
  if (!enh.params || !enh.hist.length) return;
  enh.params.spots = enh.hist.pop();
  enhRebuildHealed();
  enhArm(false);
  enhDrawSpots();
  enhInfo();
  enhSchedule();
  enhStatus('Undone.');
}
$('#enhSpotUndo').addEventListener('click', enhSpotUndo);
$('#enhSpotClear').addEventListener('click', () => {
  if (!enh.params || !enh.params.spots.length) return;
  const prev = JSON.parse(JSON.stringify(enh.params.spots));
  enh.params.spots = [];
  enhSpotsChanged(prev);
  enhStatus('Every spot put back. Undo brings them back.');
});
$('#enhSpotSize').addEventListener('input', () => { enhInfo(); enhDrawSpots(); });
$('#enhToggle').addEventListener('click', () => {
  const on = $('#enhToggle').getAttribute('aria-pressed') !== 'true';
  $('#enhToggle').setAttribute('aria-pressed', String(on));
  $('#enhToggle').textContent = on ? 'Show enhanced' : 'Show original';
  $('#enhFrame').classList.toggle('show-before', on);
});
$$('#enhSliders input[type=range]').forEach(el => el.addEventListener('input', () => {
  if (!enh.params) return;
  enh.params[el.dataset.enh] = +el.value;
  $('#' + el.id + '_out').textContent = enhFmt(el.dataset.enh, +el.value);
  enhArm(false);
  enhSchedule();
}));

$('#enhSplit').addEventListener('input', e => enhSplit(+e.target.value));
(() => {
  // The photo: drag the split; while cropping, the crop box; while removing spots, click spots.
  const f = $('#enhFrame');
  const pointAt = e => {
    const r = f.getBoundingClientRect(), fx = (e.clientX - r.left) / r.width, fy = (e.clientY - r.top) / r.height;
    return { u: enh.view.x + fx * enh.view.w, v: enh.view.y + fy * enh.view.h };
  };
  f.addEventListener('pointerdown', e => {
    if (!enh.data || enh.saving) return;
    f.setPointerCapture(e.pointerId);
    const pt = pointAt(e);
    if (enh.mode === 'crop') {
      const handle = e.target.closest && e.target.closest('.enh-handle');
      const c = enh.params.crop || { x: 0, y: 0, w: 1, h: 1 };
      const inside = pt.u >= c.x && pt.u <= c.x + c.w && pt.v >= c.y && pt.v <= c.y + c.h;
      enh.drag = { h: handle ? handle.dataset.h : inside ? 'move' : 'new', start: pt, orig: Object.assign({}, c) };
      return;
    }
    if (enh.mode === 'spots') { if (e.button === 0) enhSpotClick(pt); return; }
    enhSplit((e.clientX - f.getBoundingClientRect().left) / f.getBoundingClientRect().width * 100);
  });
  f.addEventListener('pointermove', e => {
    if (enh.mode === 'spots') { enh.cursor = pointAt(e); enhDrawSpots(); return; }
    if (!f.hasPointerCapture(e.pointerId)) return;
    if (enh.mode === 'crop') {
      if (!enh.drag) return;
      enh.params.crop = enhCropDragTo(enh.drag, pointAt(e));
      enhDrawCrop();
      enhInfo();
      return;
    }
    enhSplit((e.clientX - f.getBoundingClientRect().left) / f.getBoundingClientRect().width * 100);
  });
  const end = () => { if (enh.drag) { enh.drag = null; enhArm(false); } };
  f.addEventListener('pointerup', end);
  f.addEventListener('pointercancel', end);
  f.addEventListener('pointerleave', () => { if (enh.mode === 'spots' && enh.cursor) { enh.cursor = null; enhDrawSpots(); } });
  // The mouse wheel over the photo sizes the spot circle while removing spots.
  f.addEventListener('wheel', e => {
    if (enh.mode !== 'spots') return;
    e.preventDefault();
    const s = $('#enhSpotSize');
    s.value = Math.max(+s.min, Math.min(+s.max, +s.value + (e.deltaY < 0 ? 1 : -1) * Math.max(1, Math.round(+s.value / 8))));
    enhInfo();
    enhDrawSpots();
  }, { passive: false });
})();
// Keys pressed in the enhance view stay there (the lightbox behind it reacts to arrows and Delete).
// Esc leaves cropping or spot removal first; Enter finishes cropping; Ctrl+Z undoes a spot.
$('#enhanceDlg').addEventListener('keydown', e => {
  e.stopPropagation();
  if (e.key === 'Escape' && enh.mode) { e.preventDefault(); enhSetMode(enh.mode); }
  else if (e.key === 'Enter' && enh.mode === 'crop' && !(e.target.closest && e.target.closest('button, select, input'))) { e.preventDefault(); enhSetMode('crop'); }
  else if ((e.ctrlKey || e.metaKey) && (e.key === 'z' || e.key === 'Z') && enh.hist.length) { e.preventDefault(); enhSpotUndo(); }
});
$('#enhanceDlg').addEventListener('cancel', e => {
  if (enh.saving) { e.preventDefault(); return; }
  if (enh.mode) { e.preventDefault(); enhSetMode(enh.mode); }
});
$('#enhanceDlg').addEventListener('close', () => {
  clearTimeout(enh.armTimer);
  if (enh.mode) enhSetMode(enh.mode);
  Object.assign(enh, { id: null, src: null, healed: null, blur: null, out: null, armed: 0, hist: [], drag: null, cursor: null });
  if ($('#lightbox').open) $('#lbEnhBtn').focus();
});
window.addEventListener('resize', () => { if ($('#enhanceDlg').open) enhLayout(); });

const PAGE = 200;
/** Loads the first page (append = false) or the next one, in the chosen order. */
async function doSearch(append = false) {
  if (view.loading) return;
  view.loading = true;
  if (!append) view.matchIds = null;   // a new view: Select all applies to the one it was used in
  const q = $('#q').value.trim();
  const sort = view.group === 'folder' ? 'folder' : view.sort;
  const offset = append ? lastResults.length : 0;
  try {
    const data = await api('search', { qs: 'q=' + encodeURIComponent(q) + '&sort=' + sort + '&days=' + view.days + '&only=' + view.only + '&media=' + view.media + '&limit=' + PAGE + '&offset=' + offset });
    view.more = !!data.more;
    renderResults(append ? lastResults.concat(data.results) : data.results);
    if (!append) window.scrollTo(0, 0);
    $('#moreWrap').style.display = view.more ? '' : 'none';
    const one = lastResults.length === 1 && !view.more;
    // What the count counts: videos with the Videos switch, photos with Photos; with both, the
    // videos shown so far say whether it is "photos and videos".
    const noun = view.media === 'video' ? (one ? ' video' : ' videos')
      : view.media === 'photo' || !lastResults.some(isVideoRow) ? (one ? ' photo' : ' photos') : ' photos and videos';
    $('#viewCount').textContent = lastResults.length ? lastResults.length + (view.more ? '+' : '') + (q ? (one ? ' match' : ' matches') + (view.media ? ' (' + noun.trim() + ')' : '') : noun)
      + (view.days ? ' updated in the last ' + (view.days === 1 ? 'day' : view.days + ' days') : '') + (view.only ? (one ? ' fixed, with its original' : ' fixed, with their originals') : '') : '';
  } catch (e) {
    toast(e.message, 'err');
  } finally {
    view.loading = false;
  }
}
$('#moreBtn').addEventListener('click', () => doSearch(true));
// Load the next page by itself when "Show more" scrolls into view.
new IntersectionObserver(es => { if (es.some(e => e.isIntersecting) && view.more) doSearch(true); }, { rootMargin: '600px' })
  .observe($('#moreWrap'));
$('#sortSel').value = view.sort;
$('#groupSel').value = view.group;
$('#sortSel').addEventListener('change', () => { view.sort = $('#sortSel').value; view.autoSort = null; prefs.set('pf.sort', view.sort); doSearch(); });
// Show: recently updated photos. Turning it on orders them by the change, newest first (unless the
// order was chosen by hand meanwhile, turning it off goes back to the order before).
// The Photos / Videos switch (and the header's Videos count, which turns Videos on and off).
function setMedia(m) {
  view.media = m === 'photo' || m === 'video' ? m : '';
  document.querySelectorAll('#mediaSwitch button').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.media === view.media)));
  $('#pill-videos').title = view.media === 'video' ? 'Show photos and videos' : 'Show only your videos';
  doSearch();
}
document.querySelectorAll('#mediaSwitch button').forEach(b => b.addEventListener('click', () => setMedia(b.dataset.media)));
// Details on / off: each photo's description, fixes and file path under it, or the photos only.
// Kept, like the order and grouping.
function setDetails(on) {
  $('#results').classList.toggle('no-details', !on);
  document.querySelectorAll('#detailsSwitch button').forEach(b => b.setAttribute('aria-pressed', String((b.dataset.details === '1') === on)));
  prefs.set('pf.details', on ? '1' : '0');
}
document.querySelectorAll('#detailsSwitch button').forEach(b => b.addEventListener('click', () => setDetails(b.dataset.details === '1')));
setDetails(prefs.get('pf.details') !== '0');
// The photo view's Info button (and the I key): the description and photo details over the
// photo, or the photo alone. Kept for the next photo and the next visit.
function lbSetInfo(on) {
  $('#lightbox').classList.toggle('no-meta', !on);
  $('#lbInfoBtn').setAttribute('aria-pressed', String(on));
  prefs.set('pf.lbInfo', on ? '1' : '0');
  lbFitVideo();
}
$('#lbInfoBtn').addEventListener('click', () => lbSetInfo($('#lightbox').classList.contains('no-meta')));
lbSetInfo(prefs.get('pf.lbInfo') !== '0');

// ---- Slideshow: the photos of the view (its search, Show and Photos / Videos, in its order), or
// the selected ones; from the gallery's button or from the photo view (from that photo). The
// options (delay, transition, order, captions, videos) are kept. Two picture layers: the next
// photo is loaded in full first, then comes in over the last one.
const ss = { all: [], list: [], i: 0, timer: null, playing: true, cur: null, seq: 0, idle: null, info: new Map(), returnTo: null };
const ssOpt = (k, d) => prefs.get('pf.ss.' + k) ?? d;
function ssSave() {
  for (const [k, el] of [['delay', '#ssDelay'], ['trans', '#ssTrans'], ['order', '#ssOrder']]) prefs.set('pf.ss.' + k, $(el).value);
  prefs.set('pf.ss.captions', $('#ssCaptions').checked ? '1' : '0');
  prefs.set('pf.ss.videos', $('#ssVideos').checked ? '1' : '0');
}
function ssOrderList(keepId) {
  let l = ss.all.filter(x => $('#ssVideos').checked || x.media !== 'video');
  if ($('#ssOrder').value === 'shuffle') {
    for (let k = l.length - 1; k > 0; k--) { const j = Math.floor(Math.random() * (k + 1)); [l[k], l[j]] = [l[j], l[k]]; }
    const at = keepId ? l.findIndex(x => x.id === keepId) : -1;   // the photo shown now stays first
    if (at > 0) l.unshift(...l.splice(at, 1));
  }
  ss.list = l;
  const at = keepId ? l.findIndex(x => x.id === keepId) : -1;
  ss.i = at >= 0 ? at : 0;
}
async function ssStart(startId = null) {
  const q = $('#q').value.trim();
  const sort = view.group === 'folder' ? 'folder' : view.sort;
  let r;
  try {
    r = await api('search_ids', { qs: 'q=' + encodeURIComponent(q) + '&sort=' + sort + '&days=' + view.days + '&only=' + view.only + '&media=' + view.media });
  } catch (e) { toast(e.message, 'err'); return; }
  let all = r.ids.map((id, k) => ({ id, media: (r.media || [])[k] || 'photo' }));
  // Photos picked with the tick boxes: only those (in the view's order).
  if (!startId && selectedIds.size > 1) all = all.filter(x => selectedIds.has(x.id));
  if (!all.length) { toast('No photos to show here.', 'err'); return; }
  ss.all = all;
  $('#ssDelay').value = ssOpt('delay', '5');
  // 1.0.32's "slide" and "zoom" are now "Slide left" and "Ken Burns".
  const tr = { slide: 'slide-left', zoom: 'kenburns' }[ssOpt('trans', 'fade')] || ssOpt('trans', 'fade');
  $('#ssTrans').value = [...$('#ssTrans').options].some(o => o.value === tr) ? tr : 'fade';
  $('#ssOrder').value = ssOpt('order', 'in');
  $('#ssCaptions').checked = ssOpt('captions', '0') === '1';
  $('#ssVideos').checked = ssOpt('videos', '0') === '1';
  // Started on a video with videos off: it is shown anyway (that is what was asked for).
  if (startId && !$('#ssVideos').checked && all.find(x => x.id === startId)?.media === 'video') $('#ssVideos').checked = true;
  ssOrderList(startId);
  if (!ss.list.length) { toast('Only videos here: tick Videos in the slideshow to play them.', 'err'); return; }
  ss.returnTo = startId;
  ss.playing = true;
  ss.cur = null;
  ['#ssA', '#ssB'].forEach(s => { $(s).className = 'ss-layer'; $(s + ' img').removeAttribute('src'); });
  ssTransClass();
  if ($('#lightbox').open) $('#lightbox').close();
  $('#slideDlg').showModal();
  $('#slideDlg').focus();   // keys go to the slideshow, not the first button
  ssWake();
  ssShow(ss.i);
}
// The transitions (index.php's .ss-layer styles); Random picks one of them for each photo.
const SS_TRANS = ['fade', 'black', 'kenburns', 'slide-left', 'slide-right', 'slide-up', 'slide-down', 'cover', 'wipe', 'circle', 'zoom-in', 'zoom-out', 'blur', 'flip'];
function ssTransFor() {
  const t = $('#ssTrans').value;
  if (t !== 'random') return t;
  let pick;
  do { pick = SS_TRANS[Math.floor(Math.random() * SS_TRANS.length)]; } while (pick === $('#slideDlg').dataset.t && SS_TRANS.length > 1);
  return pick;
}
function ssTransClass() {
  const d = $('#slideDlg');
  if ($('#ssTrans').value !== 'random') d.dataset.t = $('#ssTrans').value;
  d.style.setProperty('--ss-kb', (+$('#ssDelay').value + 2.5) + 's');   // Ken Burns moves the whole time a photo shows
}
// Ken Burns: each photo its own slow move, zooming in or out towards a random side.
function ssKenBurns(layer) {
  const r = () => (Math.random() * 6 - 3).toFixed(2) + '%';
  const zoomIn = Math.random() < 0.5;
  const s = layer.style;
  s.setProperty('--kb-s0', zoomIn ? '1' : '1.18');
  s.setProperty('--kb-s1', zoomIn ? '1.18' : '1');
  s.setProperty('--kb-x0', r()); s.setProperty('--kb-y0', r());
  s.setProperty('--kb-x1', r()); s.setProperty('--kb-y1', r());
}
function ssCount() {
  $('#ssCount').textContent = (ss.i + 1).toLocaleString() + ' / ' + ss.list.length.toLocaleString();
  $('#ssPlay').textContent = ss.playing ? '❚❚' : '▶';
  $('#ssPlay').title = ss.playing ? 'Pause (Space)' : 'Play (Space)';
  $('#ssPlay').setAttribute('aria-label', ss.playing ? 'Pause' : 'Play');
}
async function ssInfo(id) {
  if (!ss.info.has(id)) ss.info.set(id, api('image_info', { qs: 'id=' + encodeURIComponent(id) }).catch(() => null));
  return ss.info.get(id);
}
async function ssCaption(id) {
  const c = $('#ssCaption');
  if (!$('#ssCaptions').checked) { c.textContent = ''; return; }
  const r = await ssInfo(id);
  if (!r || ss.list[ss.i]?.id !== id) return;
  c.textContent = r.description || '';
  const where = [...new Set([r.place_city, r.place_state, r.place_country].filter(Boolean))].join(', ');
  const when = r.taken_at && r.taken_at.length >= 10 ? dateOf(r.taken_at).toLocaleDateString(undefined, { year: 'numeric', month: 'long', day: 'numeric' }) : '';
  if (where || when) {
    const s = document.createElement('span');
    s.className = 'ss-where';
    s.textContent = [where, when].filter(Boolean).join(' · ');
    c.appendChild(s);
  }
}
// A screen-sized copy of the photo (thumb.php?screen=, made once and kept), not the original's
// megabytes: it loads quickly and fades or zooms smoothly. The original if no copy can be made.
// The next photos load (and decode) while one shows; the last few stay ready for going back.
const ssScreen = () => Math.min(3840, Math.round(Math.max(screen.width, screen.height) * (window.devicePixelRatio || 1)));
const ssReady = new Map();   // id => Promise(src or null), most recent last
function ssLoad(id) {
  if (ssReady.has(id)) { const p = ssReady.get(id); ssReady.delete(id); ssReady.set(id, p); return p; }
  const im = new Image();
  const p = new Promise(res => {
    const tryUrl = (url, fallback) => {
      im.onload = () => (im.decode ? im.decode().catch(() => {}) : Promise.resolve()).then(() => res(url));
      im.onerror = () => fallback ? tryUrl(fallback, null) : res(null);
      im.src = url;
    };
    tryUrl('thumb.php?id=' + encodeURIComponent(id) + '&screen=' + ssScreen(), 'file.php?id=' + encodeURIComponent(id));
  });
  p.im = im;   // kept while in ssReady, so the decoded picture stays ready
  ssReady.set(id, p);
  while (ssReady.size > 8) ssReady.delete(ssReady.keys().next().value);
  return p;
}
async function ssShow(i) {
  clearTimeout(ss.timer);
  if (!ss.list.length) return;
  ss.i = (i + ss.list.length) % ss.list.length;
  const item = ss.list[ss.i];
  const seq = ++ss.seq;
  ssCount();
  const v = $('#ssVideo');
  if (item.media === 'video') {
    try {
      const p = await api('video_play', { qs: 'id=' + encodeURIComponent(item.id) });
      if (seq !== ss.seq) return;
      v.hidden = false;
      v.src = p.url;
      v.onended = () => { if (seq === ss.seq && ss.playing) ssShow(ss.i + 1); };
      v.onerror = () => { if (seq === ss.seq) ss.timer = setTimeout(() => ssShow(ss.i + 1), 800); };
      if (ss.playing) v.play().catch(() => {});
    } catch (e) {
      if (seq === ss.seq) ss.timer = setTimeout(() => ssShow(ss.i + 1), 800);
    }
    ssCaption(item.id);
    return;
  }
  const src = await ssLoad(item.id);
  if (seq !== ss.seq) return;
  if (!src) { ss.timer = setTimeout(() => ssShow(ss.i + 1), 300); return; }   // could not be loaded (moved, offline): skip it
  v.pause(); v.removeAttribute('src'); v.hidden = true;
  const out = ss.cur, inc = out === $('#ssA') ? $('#ssB') : $('#ssA');
  const dlg = $('#slideDlg');
  dlg.dataset.t = ssTransFor();
  inc.classList.add('prep');
  inc.classList.remove('on', 'out');
  const img = inc.querySelector('img');
  img.src = src;
  if (img.decode) await img.decode().catch(() => {});   // decoded before it moves: no stutter
  if (seq !== ss.seq) return;
  if (dlg.dataset.t === 'kenburns') ssKenBurns(inc);
  void inc.offsetWidth;           // the starting place, without a transition
  // Next frame: the start is painted, then the move to the end is one smooth transition.
  requestAnimationFrame(() => {
    if (seq !== ss.seq) return;
    inc.classList.remove('prep');
    inc.classList.add('on');
    if (out) { out.classList.remove('on'); out.classList.add('out'); }
  });
  ss.cur = inc;
  ssCaption(item.id);
  // The next two photos load meanwhile, so each change is on time.
  for (const k of [1, 2]) {
    const nxt = ss.list[(ss.i + k) % ss.list.length];
    if (nxt && nxt.media !== 'video') ssLoad(nxt.id);
  }
  if (ss.playing) ss.timer = setTimeout(() => ssShow(ss.i + 1), +$('#ssDelay').value * 1000);
}
function ssToggle() {
  ss.playing = !ss.playing;
  ssCount();
  const v = $('#ssVideo');
  if (!v.hidden) { ss.playing ? v.play().catch(() => {}) : v.pause(); return; }
  clearTimeout(ss.timer);
  if (ss.playing) ss.timer = setTimeout(() => ssShow(ss.i + 1), +$('#ssDelay').value * 1000);
}
function ssPlaceCaption() {
  $('#ssCaption').style.bottom = $('#slideDlg').classList.contains('idle') ? '16px' : ($('#ssBar').offsetHeight + 24) + 'px';
}
window.addEventListener('resize', () => { if ($('#slideDlg').open) ssPlaceCaption(); });
function ssWake() {
  $('#slideDlg').classList.remove('idle');
  ssPlaceCaption();
  clearTimeout(ss.idle);
  // The controls fade after 3 s without the mouse moving, unless it is over them or a menu is open.
  ss.idle = setTimeout(() => {
    const a = document.activeElement;
    if ($('#ssBar').matches(':hover') || (a && a.tagName === 'SELECT' && $('#ssBar').contains(a))) return ssWake();
    $('#slideDlg').classList.add('idle');
    ssPlaceCaption();
  }, 3000);
}
// The page goes full screen, with the slideshow over it: browsers refuse full screen to a <dialog>
// itself ("Dialog elements are invalid"), which is why 1.0.32's button did nothing.
function ssFull() {
  if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
  else document.documentElement.requestFullscreen().catch(e => toast('Full screen is not available here: ' + e.message, 'err'));
}
document.addEventListener('fullscreenchange', () => {
  $('#ssFull').textContent = document.fullscreenElement ? '⛶ Exit full screen' : '⛶ Full screen';
  $('#ssFull').title = (document.fullscreenElement ? 'Exit full screen' : 'Full screen') + ' (F)';
  $('#lbFullBtn').textContent = $('#ssFull').textContent;
  $('#lbFullBtn').title = (document.fullscreenElement ? 'Exit full screen' : 'Full screen') + ' (Enter)';
  if ($('#slideDlg').open) { ssPlaceCaption(); $('#slideDlg').focus(); }
});
$('#slideBtn').addEventListener('click', () => ssStart());
$('#lbFullBtn').addEventListener('click', ssFull);
// Full screen lasts while the photo view or the slideshow shows (one opens the other); closing both leaves it.
function pfLeaveFullIfDone() {
  setTimeout(() => { if (document.fullscreenElement && !$('#lightbox').open && !$('#slideDlg').open) document.exitFullscreen().catch(() => {}); }, 0);
}
$('#lightbox').addEventListener('close', pfLeaveFullIfDone);
$('#lbSlideBtn').addEventListener('click', () => { const r = lastResults[lbIndex]; ssStart(r ? r.id : null); });
$('#ssPrev').addEventListener('click', () => ssShow(ss.i - 1));
$('#ssNext').addEventListener('click', () => ssShow(ss.i + 1));
$('#ssPlay').addEventListener('click', ssToggle);
$('#ssFull').addEventListener('click', ssFull);
$('#ssClose').addEventListener('click', () => $('#slideDlg').close());
$('#ssDelay').addEventListener('change', () => { ssSave(); ssTransClass(); if (ss.playing && $('#ssVideo').hidden) { clearTimeout(ss.timer); ss.timer = setTimeout(() => ssShow(ss.i + 1), +$('#ssDelay').value * 1000); } });
$('#ssTrans').addEventListener('change', () => { ssSave(); ssTransClass(); });
$('#ssOrder').addEventListener('change', () => { ssSave(); ssOrderList(ss.list[ss.i]?.id); ssCount(); });
$('#ssVideos').addEventListener('change', () => { ssSave(); const id = ss.list[ss.i]?.id; ssOrderList(id); if (!ss.list.length) { $('#ssVideos').checked = true; ssSave(); ssOrderList(id); } ssCount(); if (ss.list[ss.i]?.id !== id) ssShow(ss.i); });
$('#ssCaptions').addEventListener('change', () => { ssSave(); const it = ss.list[ss.i]; if (it) ssCaption(it.id); });
$('#slideDlg').addEventListener('mousemove', ssWake);
// After a choice in a menu or tick box, back to the slideshow, so the controls can hide again
// and the arrow keys move photos (not the menu).
$('#ssBar').addEventListener('change', () => setTimeout(() => { if ($('#slideDlg').open) { $('#slideDlg').focus(); ssWake(); } }, 0));
// After a click on a control button, Space is pause again (not that button).
$('#ssBar').addEventListener('click', e => { if (e.target.closest('button')) setTimeout(() => { if ($('#slideDlg').open) $('#slideDlg').focus(); }, 0); });
$('#slideDlg').addEventListener('click', e => { if (e.target.closest('.ss-stage')) ssToggle(); ssWake(); });
$('#slideDlg').addEventListener('keydown', e => {
  if (e.target.tagName === 'SELECT' && ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(e.key)) return;
  ssWake();
  if (e.key === ' ' && e.target.tagName !== 'BUTTON') { e.preventDefault(); ssToggle(); }
  else if (e.key === 'ArrowRight') { e.preventDefault(); ssShow(ss.i + 1); }
  else if (e.key === 'ArrowLeft') { e.preventDefault(); ssShow(ss.i - 1); }
  else if (e.key === 'f' || e.key === 'F') { e.preventDefault(); ssFull(); }
  else if (e.key === 'c' || e.key === 'C') { e.preventDefault(); $('#ssCaptions').click(); }
  e.stopPropagation();
});
$('#slideDlg').addEventListener('close', () => {
  clearTimeout(ss.timer); clearTimeout(ss.idle);
  ss.seq++;
  const v = $('#ssVideo'); v.pause(); v.removeAttribute('src'); v.hidden = true;
  pfLeaveFullIfDone();
  // Started from the photo view: back to the photo the slideshow ended on, if it is in the gallery.
  const last = ss.list[ss.i]?.id;
  if (ss.returnTo && last) {
    const at = lastResults.findIndex(r => r.id === last);
    if (at >= 0) openLightbox(at);
  }
});
$('#pill-videos').addEventListener('click', () => setMedia(view.media === 'video' ? '' : 'video'));
$('#pill-videos').addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setMedia(view.media === 'video' ? '' : 'video'); } });
$('#recentSel').addEventListener('change', () => {
  view.only = /^fixed/.test($('#recentSel').value) ? $('#recentSel').value : '';
  view.days = +$('#recentSel').value || 0;
  if (view.days && view.sort !== 'updated') { view.autoSort = view.sort; view.sort = 'updated'; }
  else if (!view.days && view.autoSort) { view.sort = view.autoSort; view.autoSort = null; }
  $('#sortSel').value = view.sort;
  doSearch();
});
$('#groupSel').addEventListener('change', () => { view.group = $('#groupSel').value; prefs.set('pf.group', view.group); doSearch(); });
$('#searchBtn').addEventListener('click', () => doSearch());
$('#q').addEventListener('keydown', e => { if (e.key === 'Enter') doSearch(); });

$('#scanBtn').addEventListener('click', async () => {
  $('#scanBtn').disabled = true;
  try {
    const r = await api('scan');
    setStats(r.stats);
    const newCount = r.new_files ?? r.new_or_changed ?? 0;
    const parts = [`Found ${r.found} images, ${newCount} new`];
    const meta = [];
    if (r.meta_gps)   meta.push(`${r.meta_gps} GPS`);
    if (r.meta_date)  meta.push(`${r.meta_date} dates`);
    if (r.meta_faces) meta.push(`${r.meta_faces} face-tagged`);
    if (meta.length)  parts.push(`refreshed metadata on ${meta.join(' / ')}`);
    let msg = parts.join('. ') + '.';
    if (r.indexing) msg += ' Describing the new ones now.';
    else if (newCount) msg += ' Click Start indexing to describe them.';
    if (r.skipped_dirs.length) msg += ' Skipped (not found): ' + r.skipped_dirs.join(', ');
    toast(msg);
    if (r.indexing) refreshWorkerStatus();
  } catch (e) { toast(e.message, 'err'); }
  $('#scanBtn').disabled = false;
});

let workerPollTimer = null;
let workerWasActive = false;

// New photos are added and described by themselves (the folder watch): when more are indexed,
// show them, unless the user is in the middle of something (scrolled down, photos selected, a
// dialog open); then they appear on the next search.
function showNewPhotos(s) {
  if (shownIndexed === null) { shownIndexed = s.indexed; return; }
  if (s.indexed <= shownIndexed || Date.now() - lastNewPhotosRefresh < 15000) return;
  if (window.scrollY >= 200 || selectedIds.size || document.querySelector('dialog[open]') || view.loading) return;
  shownIndexed = s.indexed;
  lastNewPhotosRefresh = Date.now();
  doSearch();
}

async function refreshWorkerStatus() {
  try {
    const w = await api('worker_status');
    if (typeof w.indexed === 'number') showNewPhotos({ indexed: w.indexed });
    const pill = $('#pill-worker');
    const setupNeeded = (w.last_log || '').toLowerCase().startsWith('setup-required');
    if (setupNeeded) showSetupBanner(w.last_log.replace(/^setup-required:\s*/i, ''));
    if (w.watchdog && w.watchdog.attempted) {
      const msg = w.watchdog.reason.startsWith('launched')
        ? `Worker auto-relaunched (attempt ${w.watchdog.attempt}/3)`
        : `Watchdog failed: ${w.watchdog.reason}`;
      toast(msg, w.watchdog.reason.startsWith('launched') ? 'ok' : 'err', 4000);
    }
    if (w.alive) {
      pill.classList.remove('err'); pill.classList.add('ok');
      pill.querySelector('.num').textContent = w.active ? 'indexing' : (setupNeeded ? 'setup needed' : 'idle');
      pill.title = `Worker is running and ${w.active ? 'actively indexing' : 'idle'}. Last heartbeat: ${w.seconds_since_heartbeat}s ago. ${w.last_log || ''}`;
    } else {
      pill.classList.remove('ok'); pill.classList.add('err');
      pill.querySelector('.num').textContent = 'offline';
      pill.title = 'Worker is not running. Run install.bat once, or click Index Now to launch it.';
    }
    if (w.active) {
      $('#indexBtn').style.display = 'none';
      $('#stopBtn').style.display = '';
      $('#indexbar').style.display = '';
      const s = await api('stats');
      setStats(s);
      const done = s.indexed + s.errors;
      $('#prog').max = s.total || 1;
      $('#prog').value = done;
      $('#progtxt').textContent = ` ${done}/${s.total} (+${w.last_processed} this session)`;
      workerWasActive = true;
    } else {
      $('#indexBtn').style.display = '';
      $('#stopBtn').style.display = 'none';
      if (workerWasActive) {
        workerWasActive = false;
        const s = await api('stats');
        setStats(s);
        $('#indexbar').style.display = 'none';
        if (w.last_log && w.last_log.indexOf('idle') === 0) {
          toast('Indexing complete');
        } else if (w.last_log) {
          toast(w.last_log);
        }
      }
    }
    return w;
  } catch (e) { /* swallow polling errors */ return null; }
}

async function waitForWorker(maxSeconds = 15) {
  for (let i = 0; i < maxSeconds; i++) {
    const w = await api('worker_status').catch(() => null);
    if (w && w.alive) return w;
    await new Promise(r => setTimeout(r, 1000));
  }
  return null;
}

async function startIndexing() {
  let w = await api('worker_status');
  if (!w.alive) {
    toast('Starting the worker...');
    try {
      const r = await api('worker_launch', { body: {} });
      if (!r.ok) { toast(r.error || 'Could not launch worker. Did you run install.bat?', 'err', 8000); return; }
    } catch (e) {
      toast('Worker not installed. Run install.bat in the photo-finder folder first.', 'err', 8000);
      return;
    }
    w = await waitForWorker(15);
    if (!w) { toast('Worker did not come online in 15s. Try again or run install.bat.', 'err', 6000); return; }
  }
  const ps = await api('provider_status');
  if (!ps.configured) {
    showSetupBanner(ps.message);
    toast(ps.message, 'err', 5000);
    return;
  }
  try {
    await api('worker_start');
    toast('Indexing started');
    await refreshWorkerStatus();
  } catch (e) { toast(e.message, 'err'); }
}

// ---- AI provider setup ----
function showSetupBanner(message) {
  if (message) $('#setupText').textContent = message;
  $('#setupBanner').classList.add('show');
}
async function checkProviderSetup() {
  try {
    const ps = await api('provider_status');
    if (ps.configured) $('#setupBanner').classList.remove('show');
    else showSetupBanner(ps.message);
  } catch (e) { /* page still works without it */ }
}
$('#setupBtn').addEventListener('click', () => { settingsTab = 'describe'; $('#settingsBtn').click(); });

async function stopIndexing() {
  try {
    await api('worker_stop');
    toast('Stop signal sent. Worker will finish current batch.');
    await refreshWorkerStatus();
  } catch (e) { toast(e.message, 'err'); }
}

$('#indexBtn').addEventListener('click', startIndexing);
$('#stopBtn').addEventListener('click', stopIndexing);

workerPollTimer = setInterval(refreshWorkerStatus, 3000);
refreshWorkerStatus();

async function exportLoop() {
  indexing = true;
  $('#exportBtn').style.display = 'none';
  $('#indexBtn').style.display = 'none';
  $('#stopBtn').style.display = '';
  $('#indexbar').style.display = '';
  while (indexing) {
    try {
      const r = await api('export_tick');
      setStats(r.stats);
      const total = r.stats.indexed || 1;
      const done = r.stats.exported + r.stats.export_errors;
      $('#prog').max = total;
      $('#prog').value = done;
      $('#progtxt').textContent = ` embedding ${done}/${total}`;
      if (r.message) { toast(r.message, 'err'); indexing = false; break; }
      if (r.processed === 0 && r.errors === 0) { indexing = false; toast('Metadata embedding complete'); break; }
      if (r.errors > 0 && r.processed === 0) { indexing = false; toast(`${r.errors} write errors. Check Settings → Reset export errors.`, 'err'); break; }
    } catch (e) { toast(e.message, 'err'); indexing = false; break; }
  }
  $('#exportBtn').style.display = '';
  $('#indexBtn').style.display = '';
  $('#stopBtn').style.display = 'none';
}
$('#exportBtn').addEventListener('click', exportLoop);

$('#purgeMissingBtn').addEventListener('click', async () => {
  if (!confirm('Scan the index for rows whose file no longer exists on disk and remove them? (Files on disk are not touched. Just cleans up the search index so broken thumbnails stop appearing.)')) return;
  $('#purgeMissingBtn').disabled = true;
  try {
    const r = await api('purge_missing');
    toast(`Removed ${r.removed} broken entries from ${r.scanned} scanned`);
    if (r.stats) setStats(r.stats);
  } catch (e) { toast(e.message, 'err'); }
  $('#purgeMissingBtn').disabled = false;
});

$('#purgeExcludedBtn').addEventListener('click', async () => {
  if (!confirm('Remove already-indexed photos whose path contains any of the excluded folder names? Files stay on disk; only the search-index entries are removed.')) return;
  $('#purgeExcludedBtn').disabled = true;
  try {
    const r = await api('purge_excluded');
    toast(`Removed ${r.removed} indexed photos from excluded folders`);
    if (r.stats) setStats(r.stats);
  } catch (e) { toast(e.message, 'err'); }
  $('#purgeExcludedBtn').disabled = false;
});

$('#detectExiftoolBtn').addEventListener('click', async () => {
  $('#detectExiftoolBtn').disabled = true;
  try {
    const r = await api('detect_exiftool');
    if (r.found) {
      $('#exiftoolPath').value = r.exiftool_path;
      toast('Found: ' + r.exiftool_path);
    } else {
      toast('Could not auto-detect ExifTool. Paste the full path to exiftool.exe.', 'err', 5000);
    }
  } catch (e) { toast(e.message, 'err'); }
  $('#detectExiftoolBtn').disabled = false;
});

function updateBackendVisibility() {
  const b = $('#backend').value;
  $$('.provider-panel').forEach(p => p.classList.toggle('show', p.dataset.provider === b));
  $('#testResult').textContent = '';
  if (b === 'local') localCheck();
}
$('#backend').addEventListener('change', updateBackendVisibility);

function providerFields() {
  const body = {
    backend: $('#backend').value,
    model: $('#model').value,
    openai_base_url: $('#openaiUrl').value.trim(),
    openai_model: $('#openaiModel').value.trim(),
    local_base_url: $('#localUrl').value.trim(),
    local_model: $('#localModel').value.trim(),
  };
  if ($('#apiKey').value.trim()) body.api_key = $('#apiKey').value.trim();
  if ($('#openaiKey').value.trim()) body.openai_api_key = $('#openaiKey').value.trim();
  return body;
}

async function listModels(backend, urlSel, keySel, listSel, btnSel) {
  $(btnSel).disabled = true;
  try {
    const body = { backend, base_url: $(urlSel).value.trim() };
    if (keySel && $(keySel).value.trim()) body.api_key = $(keySel).value.trim();
    const r = await api('provider_models', { body });
    if (!r.ok) { toast(r.error, 'err', 6000); return; }
    const dl = $(listSel);
    dl.textContent = '';
    r.models.forEach(m => { const o = document.createElement('option'); o.value = m; dl.appendChild(o); });
    toast(r.models.length ? r.models.length + ' models found: pick one in the Model box.' : 'The server lists no models.', r.models.length ? 'ok' : 'err', 4000);
  } catch (e) { toast(e.message, 'err'); }
  finally { $(btnSel).disabled = false; }
}
$('#openaiListBtn').addEventListener('click', () => listModels('openai', '#openaiUrl', '#openaiKey', '#openaiModels', '#openaiListBtn'));
$('#localListBtn').addEventListener('click', () => listModels('local', '#localUrl', null, '#localModels', '#localListBtn'));

// ---- The free option: check this PC, get Ollama, download a model ----
const gb = b => (b / 1024 ** 3).toFixed(b >= 10 * 1024 ** 3 ? 0 : 1) + ' GB';
let pullTimer = null;
async function localCheck(refresh = false) {
  $('#lcRecheck').disabled = true;
  try {
    const r = await api('local_check', { qs: 'base_url=' + encodeURIComponent($('#localUrl').value.trim()) + (refresh ? '&refresh=1' : '') });
    if (!r.ok) { $('#lcVerdict').textContent = r.error; return; }
    const gpus = r.pc.gpus || [];
    const best = gpus.slice().sort((a, b) => b.vram - a.vram)[0];
    $('#lcPc').textContent = (best ? best.name + (best.vram ? ', ' + gb(best.vram) + ' video memory' : '') : 'No graphics card found')
      + (r.pc.ram ? ' · ' + gb(r.pc.ram) + ' memory' : '');
    const o = r.ollama;
    $('#lcGetOllama').style.display = o.running || o.installed ? 'none' : '';
    $('#lcOllama').textContent = o.running ? 'Running' + (o.version ? ' (version ' + o.version + ')' : '')
      : o.installed ? 'Installed but not running: start Ollama from the Start menu, then Check again.'
      : 'Not installed. Ollama is free; install it, then Check again.';
    const pull = $('#lcPull');
    pull.style.display = 'none';
    const vision = (o.models || []).filter(m => m.vision !== false);
    const current = $('#localModel').value.trim();
    if (!o.running) {
      $('#lcModel').textContent = 'Needs Ollama first.';
    } else if (current && vision.some(m => m.name === current)) {
      $('#lcModel').textContent = 'Using ' + current + '.';
    } else if (vision.length) {
      $('#localModel').value = vision[0].name;
      $('#lcModel').textContent = 'Using ' + vision[0].name + ' (found in Ollama). Save to keep it.';
    } else {
      $('#lcModel').textContent = 'No model that reads pictures yet.';
      pull.textContent = 'Download ' + r.recommended.model + ' (' + r.recommended.size + ')';
      pull.dataset.model = r.recommended.model;
      pull.style.display = '';
    }
    const v = $('#lcVerdict');
    v.className = 'lc-verdict ' + (r.tier === 'gpu' ? 'good' : 'slow');
    v.textContent = r.tier === 'gpu'
      ? 'This PC has a graphics card suited to local models: expect a few seconds per photo.'
      : 'No graphics card suited to local models, so expect a minute or more per photo'
        + (r.photos ? ' (days for your ' + r.photos.toLocaleString() + ' photos)' : '')
        + '. The Test button measures it; a cloud option is much faster.';
    if (r.pull && !r.pull.done) watchPull();
  } catch (e) { $('#lcVerdict').textContent = e.message; }
  finally { $('#lcRecheck').disabled = false; }
}
function watchPull() {
  if (pullTimer) return;
  const prog = $('#lcProg');
  prog.style.display = '';
  $('#lcPull').disabled = true;
  pullTimer = setInterval(async () => {
    try {
      const p = (await api('local_pull_status')).pull;
      if (!p) return;
      const pct = p.total ? Math.floor(100 * p.completed / p.total) : 0;
      prog.value = pct;
      $('#lcModel').textContent = p.done
        ? (p.error ? 'Download failed: ' + p.error : 'Downloaded ' + p.model + '.')
        : 'Downloading ' + p.model + ': ' + (p.total ? pct + '% (' + gb(p.completed) + ' of ' + gb(p.total) + ')' : p.status || 'starting') + '. You can keep using Photo Finder.';
      if (p.done) {
        clearInterval(pullTimer); pullTimer = null;
        prog.style.display = 'none';
        $('#lcPull').disabled = false;
        if (!p.error) { $('#localModel').value = p.model; localCheck(); }
      }
    } catch (e) { /* keep polling */ }
  }, 1000);
}
$('#lcRecheck').addEventListener('click', () => localCheck(true));
$('#lcGetOllama').addEventListener('click', () => window.open('https://ollama.com/download/windows', '_blank', 'noopener'));
$('#lcPull').addEventListener('click', async () => {
  const r = await api('local_pull', { body: { model: $('#lcPull').dataset.model, base_url: $('#localUrl').value.trim() } });
  if (!r.ok) { toast(r.error, 'err', 6000); return; }
  watchPull();
});

$('#testProviderBtn').addEventListener('click', async () => {
  const btn = $('#testProviderBtn');
  btn.disabled = true;
  $('#testResult').textContent = 'Testing… (a local model can take a minute the first time)';
  try {
    const r = await api('provider_test', { body: providerFields() });
    let est = '';
    const total = parseInt(($('#pill-total .num').textContent || '').replace(/\D/g, ''), 10);
    if (r.ok && total > 0) {   // a real photo is bigger than the test picture: a lower bound
      const h = r.seconds * total / 3600;
      est = ' At this speed your ' + total.toLocaleString() + ' photos take at least '
        + (h < 1 ? Math.max(1, Math.round(h * 60)) + ' minutes.' : h < 48 ? Math.round(h) + ' hours.' : Math.round(h / 24) + ' days.');
    }
    $('#testResult').textContent = r.ok
      ? '✓ ' + r.label + ' answered in ' + r.seconds + ' s: "' + r.description + '".' + est
      : '✗ ' + r.error;
  } catch (e) { $('#testResult').textContent = '✗ ' + e.message; }
  finally { btn.disabled = false; }
});

async function refreshReindexBox() {
  try {
    const r = await api('model_stats');
    const box = $('#reindexBox');
    if (!r.current || !r.other) { box.style.display = 'none'; return; }
    $('#reindexText').textContent = r.other + ' indexed photo(s) were described by a different model, or before Photo Finder recorded the model. '
      + 'Re-describing them sends them to ' + r.current + ' (cloud costs apply). Until each one is redone, its current description stays searchable.';
    $('#reindexBtn').dataset.armed = '';
    $('#reindexBtn').textContent = 'Re-describe them with the current model';
    box.style.display = '';
  } catch (e) { /* optional */ }
}
$('#reindexBtn').addEventListener('click', async () => {
  const btn = $('#reindexBtn');
  if (!btn.dataset.armed) {   // two clicks instead of a confirm() dialog
    btn.dataset.armed = '1';
    btn.textContent = 'Click again to queue them';
    return;
  }
  btn.disabled = true;
  try {
    const r = await api('reindex_other', { body: {} });
    if (!r.ok) { toast(r.error, 'err', 6000); return; }
    toast(r.queued + ' photo(s) queued. Start indexing to re-describe them.', 'ok', 6000);
    if (r.stats) setStats(r.stats);
    await refreshReindexBox();
  } catch (e) { toast(e.message, 'err'); }
  finally { btn.disabled = false; }
});

// Settings > Photo folders: how video support stands (api video_status).
async function videoStatusShow() {
  const el = $('#videoStatus');
  el.textContent = '';
  let v;
  try { v = await api('video_status'); } catch (e) { return; }
  const mb = b => Math.round(b / 1048576);
  const counts = (v.videos || v.waiting) ? ` ${v.videos.toLocaleString()} videos indexed` + (v.waiting ? `, ${v.waiting.toLocaleString()} waiting.` : '.') : '';
  if (v.state === 'ready') el.textContent = `Video support is set up (FFmpeg ${v.version}).` + counts;
  else if (v.state === 'downloading') el.textContent = `Downloading FFmpeg: ${mb(v.bytes || 0)} of ${mb(v.total)} MB.` + counts;
  else if (v.state === 'failed') el.textContent = `The FFmpeg download failed (${v.error || 'no details'}); it is tried again within the hour.` + counts;
  else el.textContent = v.enabled ? 'FFmpeg is downloaded when the first video is indexed.' + counts : '';
}

$('#settingsBtn').addEventListener('click', async () => {
  const s = await api('settings_get');
  petsLoad(s.pets);
  $('#petStatus').textContent = '';
  $('#photoDirs').value = (s.photo_dirs || []).join('\n');
  $('#excludedDirs').value = (s.excluded_dirs || []).join('\n');
  $('#backend').value = s.backend || 'local';
  const modelSel = $('#model');
  modelSel.textContent = '';
  Object.entries(s.anthropic_models || {}).forEach(([id, label]) => {
    const o = document.createElement('option'); o.value = id; o.textContent = label; modelSel.appendChild(o);
  });
  modelSel.value = s.model;
  $('#apiKey').value = '';
  $('#apiKey').placeholder = s.api_key_set ? '(saved; leave blank to keep)' : 'sk-ant-...';
  $('#openaiUrl').value = s.openai_base_url || '';
  $('#openaiKey').value = '';
  $('#openaiKey').placeholder = s.openai_api_key_set ? '(saved; leave blank to keep)' : '';
  $('#openaiModel').value = s.openai_model || '';
  $('#localUrl').value = s.local_base_url || 'http://localhost:11434/v1';
  $('#localModel').value = s.local_model || '';
  refreshReindexBox();
  $('#maxDim').value = s.max_image_dim;
  $('#batchSize').value = s.batch_size;
  $('#exiftoolPath').value = s.exiftool_path || s.exiftool_path_suggested || '';
  $('#exiftoolPathHint').textContent = s.exiftool_path_suggested && !s.exiftool_path
    ? '✓ Auto-detected at ' + s.exiftool_path_suggested + ' — click Save to confirm.'
    : 'Bundled with Photo Finder.';
  $('#expDescription').checked = s.export_description;
  $('#expTags').checked = s.export_tags;
  $('#expOcrText').checked = s.export_ocr_text;
  $('#expReplaceDesc').checked = s.export_replace_description;
  $('#expOverwriteOrig').checked = s.export_overwrite_original;
  $('#updateAuto').checked = s.update_check !== false;
  $('#watchFolders').checked = s.watch_folders !== false;
  $('#videosOn').checked = s.videos !== false;
  videoStatusShow();
  $('#expBatchSize').value = s.export_batch_size;
  // Fix blur
  const gm = $('#geminiModel');
  gm.textContent = '';
  Object.entries(s.gemini_models || {}).forEach(([id, m]) => {
    const o = document.createElement('option'); o.value = id; o.textContent = m.label; o.dataset.cost = m.cost; gm.appendChild(o);
  });
  gm.value = s.gemini_model;
  fbShowCost();
  $('#geminiKey').value = '';
  $('#geminiKey').placeholder = s.gemini_api_key_set ? '(saved; leave blank to keep)' : '';
  $('#falKey').value = '';
  $('#falKey').placeholder = s.fal_api_key_set ? '(saved; leave blank to keep)' : '';
  fbSetupShow({ ready: s.deblur_ready, setup: null, download_mb: s.deblur_download_mb });
  updateBackendVisibility();
  showSettingsTab(settingsTab);
  settingsTab = 'folders';
  $('#settingsDlg').showModal();
});
// Cancel, × and Esc close without saving; the next open reloads the saved settings.
$('#closeSettings').addEventListener('click', () => $('#settingsDlg').close());
$('#cancelSettingsBtn').addEventListener('click', () => $('#settingsDlg').close());

// ---- Settings > Pets (lib/Pets.php): the pets the describing AI names when it sees them ----
function petRow(p = {}) {
  const row = document.createElement('div');
  row.className = 'pet-row';
  const mk = (type, cls, ph, val, label) => {
    const i = document.createElement('input');
    i.type = type; i.className = cls; i.placeholder = ph; i.value = val ?? ''; i.setAttribute('aria-label', label);
    return i;
  };
  const name = mk('text', 'pet-name', 'Name', p.name, 'Pet name');
  name.maxLength = 40;
  const looks = mk('text', 'pet-looks', 'e.g. white dog, floppy ears', p.looks, 'What it looks like');
  looks.maxLength = 200;
  const from = mk('number', 'pet-from', 'e.g. 2016', p.from, 'In photos since (year)');
  const until = mk('number', 'pet-until', 'optional', p.until, 'In photos until (year), if it is no longer with you');
  [from, until].forEach(i => { i.min = 1900; i.max = new Date().getFullYear() + 1; });
  const del = document.createElement('button');
  del.type = 'button';
  del.textContent = 'Remove';
  del.setAttribute('aria-label', 'Remove ' + (p.name || 'this pet'));
  del.addEventListener('click', () => row.remove());
  row.append(name, looks, from, until, del);
  return row;
}
function petsLoad(pets) {
  const box = $('#petRows');
  box.textContent = '';
  (pets || []).forEach(p => box.appendChild(petRow(p)));
  if (!box.children.length) box.appendChild(petRow());
}
$('#petAddBtn').addEventListener('click', () => {
  const r = petRow();
  $('#petRows').appendChild(r);
  r.querySelector('input').focus();
});
$('#petSaveBtn').addEventListener('click', async () => {
  const pets = [...$$('#petRows .pet-row')].map(r => ({
    name: r.querySelector('.pet-name').value, looks: r.querySelector('.pet-looks').value,
    from: r.querySelector('.pet-from').value, until: r.querySelector('.pet-until').value,
  })).filter(p => p.name.trim());
  $('#petSaveBtn').disabled = true;
  try {
    const r = await api('pets_save', { body: { pets } });
    petsLoad(r.pets);
    if (r.stats) setStats(r.stats);
    $('#petStatus').textContent = 'Saved. ' + (r.queued
      ? r.queued.toLocaleString() + (r.queued === 1 ? ' photo that may show one of your animals is' : ' photos that may show one of your animals are') + ' waiting to be described again with the names: click Start indexing.'
      : 'No photos need describing again.');
  } catch (e) {
    $('#petStatus').textContent = e.message;
  }
  $('#petSaveBtn').disabled = false;
});

// Settings tabs (arrow keys move between them, as for any tab list).
let settingsTab = 'folders';
function showSettingsTab(name) {
  $$('#settingsDlg [role="tab"]').forEach(t => {
    const on = t.id === 'setTab-' + name;
    t.setAttribute('aria-selected', on ? 'true' : 'false');
    t.tabIndex = on ? 0 : -1;
    $('#' + t.getAttribute('aria-controls')).hidden = !on;
  });
  $('#settingsDlg .dlg-body').scrollTop = 0;
}
$$('#settingsDlg [role="tab"]').forEach(t => {
  t.addEventListener('click', () => showSettingsTab(t.id.replace('setTab-', '')));
  t.addEventListener('keydown', e => {
    if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) return;
    const tabs = [...$$('#settingsDlg [role="tab"]')];
    let i = tabs.indexOf(t);
    i = e.key === 'Home' ? 0 : e.key === 'End' ? tabs.length - 1 : (i + (e.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
    showSettingsTab(tabs[i].id.replace('setTab-', ''));
    tabs[i].focus();
    e.preventDefault();
  });
});

$('#saveSettingsBtn').addEventListener('click', async () => {
  const dirs = $('#photoDirs').value.split(/\r?\n/).map(s => s.trim()).filter(Boolean);
  const excluded = $('#excludedDirs').value.split(/\r?\n/).map(s => s.trim()).filter(Boolean);
  const body = {
    photo_dirs: dirs,
    excluded_dirs: excluded,
    ...providerFields(),
    max_image_dim: parseInt($('#maxDim').value, 10),
    batch_size: parseInt($('#batchSize').value, 10),
  };
  body.exiftool_path = $('#exiftoolPath').value.trim();
  body.export_description = $('#expDescription').checked;
  body.export_tags = $('#expTags').checked;
  body.export_ocr_text = $('#expOcrText').checked;
  body.export_replace_description = $('#expReplaceDesc').checked;
  body.export_overwrite_original = $('#expOverwriteOrig').checked;
  body.update_check = $('#updateAuto').checked;
  body.watch_folders = $('#watchFolders').checked;
  body.videos = $('#videosOn').checked;
  body.export_batch_size = parseInt($('#expBatchSize').value, 10);
  if ($('#geminiKey').value.trim()) body.gemini_api_key = $('#geminiKey').value.trim();
  if ($('#geminiModel').value) body.gemini_model = $('#geminiModel').value;
  if ($('#falKey').value.trim()) body.fal_api_key = $('#falKey').value.trim();
  try {
    await api('settings_save', { body });
    toast('Settings saved');
    $('#settingsDlg').close();
    checkProviderSetup();
  } catch (e) { toast(e.message, 'err'); }
});

// ---- Settings > Fix blur: the on-PC runtime's state and its one-time download ----
function fbShowCost() {
  const o = $('#geminiModel').selectedOptions[0];
  $('#geminiCost').textContent = o ? o.dataset.cost + ', billed by Google to your account' : 'billed by Google to your account';
}
$('#geminiModel').addEventListener('change', fbShowCost);
// Check: saves a key typed in first (so the check is of that key), then asks fal.ai (free).
$('#falCheckBtn').addEventListener('click', async () => {
  const st = $('#falState');
  $('#falCheckBtn').disabled = true;
  st.textContent = 'Checking…';
  try {
    if ($('#falKey').value.trim()) {
      await api('settings_save', { body: { fal_api_key: $('#falKey').value.trim() } });
      $('#falKey').value = '';
      $('#falKey').placeholder = '(saved; leave blank to keep)';
    }
    const r = await api('fal_check', { body: {} });
    st.textContent = r.ok ? 'fal.ai: the key works. SeedVR2 and Topaz Recover are offered in Quick.' : 'fal.ai: ' + r.message;
  } catch (e) { st.textContent = 'Could not check: ' + e.message; }
  $('#falCheckBtn').disabled = false;
});
let fbTimer = null;
function fbSetupShow(s) {
  const st = s.setup, btn = $('#fbSetupBtn'), prog = $('#fbSetupProg');
  clearTimeout(fbTimer);
  if (s.ready) {
    $('#fbLocalState').textContent = '✓ Set up and ready.';
    btn.style.display = 'none'; prog.style.display = 'none';
    return;
  }
  if (st && !st.done && !st.error) {
    const pct = st.total ? Math.floor(100 * st.got / st.total) : 0;
    $('#fbLocalState').textContent = st.status === 'installing' ? 'Installing…' : `Downloading ${st.file || ''}… ${pct}%`;
    prog.style.display = ''; prog.value = pct;
    btn.style.display = 'none';
    fbTimer = setTimeout(async () => { try { fbSetupShow(await api('deblur_setup_status')); } catch (e) {} }, 1500);
    return;
  }
  prog.style.display = 'none';
  $('#fbLocalState').textContent = (st && st.error ? 'Setup failed: ' + st.error + ' ' : '')
    + `Not set up yet: a one-time download of about ${s.download_mb} MB (the model and the program that runs it), when you first use Fix blur or now.`;
  btn.style.display = ''; btn.textContent = st && st.error ? 'Try again' : 'Set up now';
}
$('#fbSetupBtn').addEventListener('click', async () => {
  try { fbSetupShow(await api('deblur_setup', { body: {} })); } catch (e) { toast(e.message, 'err', 6000); }
});

$('#resetErrorsBtn').addEventListener('click', async () => {
  if (!confirm('Re-queue all errored images for indexing AND export?')) return;
  const r1 = await api('reset_errors');
  const r2 = await api('export_reset_errors');
  setStats(r2.stats);
  toast(`Reset ${r1.reset} index errors and ${r2.reset} export errors`);
});

$('#clearAllBtn').addEventListener('click', async () => {
  if (!confirm('Delete entire index? This does NOT delete photos, only the cached descriptions.')) return;
  const r = await api('clear_all');
  setStats(r.stats);
  renderResults([]);
  toast('Index cleared');
});

// ---- Items dialog (errors + pending) ----
let errState = { tab: 'index', showAck: false, index: [], export: [], pending: [] };

async function openErrorsDlg(tab) {
  if (tab) errState.tab = tab;
  await loadErrors();
  $('#errorsDlg').showModal();
}

async function loadErrors() {
  try {
    const r = await api('errors_list');
    errState.index = r.index_errors || [];
    errState.export = r.export_errors || [];
    errState.pending = r.pending || [];
    setStats(r.stats);
    renderErrors();
  } catch (e) { toast(e.message, 'err'); }
}

function renderErrors() {
  $$('#errorsDlg [data-err-tab]').forEach(b => {
    b.classList.toggle('tab-active', b.dataset.errTab === errState.tab);
  });
  const idxOpen = errState.index.filter(e => !e.acknowledged).length;
  const expOpen = errState.export.filter(e => !e.acknowledged).length;
  $('#errIndexCount').textContent = idxOpen;
  $('#errExportCount').textContent = expOpen;
  $('#errPendingCount').textContent = errState.pending.length;

  const isPending = errState.tab === 'pending';
  const isExport  = errState.tab === 'export';
  const title = isPending ? 'Pending' : (isExport ? 'Embed errors' : 'Indexing errors');
  $('#errorsDlgTitle').textContent = title;

  // Show/hide the "show acknowledged" toggle (not meaningful for pending)
  const ackLabel = $('#errShowAck').parentElement;
  ackLabel.style.display = isPending ? 'none' : '';

  const list = isPending ? errState.pending
             : isExport  ? errState.export
             :             errState.index;
  const visible = (isPending || errState.showAck) ? list : list.filter(e => !e.acknowledged);

  if (isPending) {
    $('#errSummaryText').textContent =
      `${visible.length} photo${visible.length === 1 ? '' : 's'} waiting to be indexed (oldest first)`;
  } else {
    const open = list.filter(e => !e.acknowledged).length;
    const ack  = list.length - open;
    const label = isExport ? 'embed errors' : 'indexing errors';
    $('#errSummaryText').textContent =
      `${visible.length} shown · ${open} open · ${ack} acknowledged ${label}`;
  }

  // Bulk action buttons — relabel/disable based on tab
  $('#retryAllErrorsBtn').style.display = isPending ? 'none' : '';
  $('#ackAllErrorsBtn').style.display   = isPending ? 'none' : '';

  const container = $('#errList');
  container.innerHTML = '';
  if (!visible.length) {
    const empty = isPending
      ? 'No photos waiting. Run Scan or Start indexing to queue more.'
      : `No ${errState.showAck ? '' : 'open '}${isExport ? 'embed errors' : 'indexing errors'}. 🎉`;
    container.innerHTML = `<div class="err-empty">${empty}</div>`;
    return;
  }
  const frag = document.createDocumentFragment();
  visible.forEach(e => {
    const div = document.createElement('div');
    div.className = 'err-item' + (e.acknowledged ? ' acknowledged' : '');
    let infoLine;
    if (isPending) {
      const sizeKb = e.size ? Math.round(e.size / 1024) + ' KB' : '';
      const manual = +e.description_manual ? '<span class="err-ack-badge">manual — worker skips</span>' : '';
      infoLine = `<div class="err-msg" style="color:var(--mute)">${sizeKb}${manual}</div>`;
    } else {
      const errText = isExport ? (e.export_error || '') : (e.error || '');
      infoLine = `<div class="err-msg">${escapeHtml(errText) || '(no error message)'}</div>`;
    }
    const ackBadge = (!isPending && e.acknowledged) ? '<span class="err-ack-badge">acknowledged</span>' : '';
    const actions = isPending
      ? `<button type="button" data-act="edit">Edit</button>
         <button type="button" data-act="delete" class="danger">Delete</button>`
      : `<button type="button" data-act="retry">Retry</button>
         <button type="button" data-act="ack">${e.acknowledged ? 'Un-ack' : 'Acknowledge'}</button>
         <button type="button" data-act="edit">Edit</button>
         <button type="button" data-act="delete" class="danger">Delete</button>`;
    div.innerHTML = `
      <img loading="lazy" src="thumb.php?id=${e.id}" alt="" title="Open">
      <div class="err-info">
        <div class="err-path">${escapeHtml(e.path)}${ackBadge}</div>
        ${infoLine}
      </div>
      <div class="err-actions">${actions}</div>`;
    div.querySelector('img').addEventListener('click', () => openErrorInLightbox(e));
    div.querySelectorAll('button[data-act]').forEach(b => {
      b.addEventListener('click', () => handleErrorAction(e, b.dataset.act));
    });
    frag.appendChild(div);
  });
  container.appendChild(frag);
}

function openErrorInLightbox(e) {
  // Stage this one row so lightbox + edit work normally.
  lastResults = [{
    id: e.id, path: e.path,
    description: '', tags: '', faces: '',
  }];
  openLightbox(0);
}

async function handleErrorAction(e, act) {
  const type = errState.tab === 'export' ? 'export' : 'index';
  try {
    if (act === 'retry') {
      await api('retry_error', { body: { id: e.id, type } });
      toast(type === 'export' ? 'Queued for re-embed' : 'Queued for re-index');
    } else if (act === 'ack') {
      if (e.acknowledged) {
        // Un-acknowledge: re-set status by calling retry semantics minus the queue-back
        // Simplest: just flip back via a direct flag — we don't have a dedicated API, so
        // reuse retry for index errors (it clears + requeues). For export, retry also clears.
        // To purely un-ack without retry, hit acknowledge with type but the API only sets to 1.
        // Cheapest path: call retry_error which clears the ack flag too.
        await api('retry_error', { body: { id: e.id, type } });
        toast('Un-acknowledged and queued for retry');
      } else {
        await api('acknowledge_error', { body: { id: e.id, type } });
        toast('Acknowledged');
      }
    } else if (act === 'edit') {
      openErrorInLightbox(e);
      setTimeout(openEditor, 100);
      return;
    } else if (act === 'delete') {
      if (!confirm('Remove this entry from the index? The photo file on disk is NOT deleted.')) return;
      await api('delete_image', { body: { id: e.id } });
      toast('Removed from index');
    }
    await loadErrors();
  } catch (err) { toast(err.message, 'err'); }
}

$('#pill-errors').addEventListener('click', () => openErrorsDlg('index'));
$('#pill-pending').addEventListener('click', () => openErrorsDlg('pending'));
$('#pill-exported').addEventListener('click', () => openErrorsDlg('export'));
$('#closeErrors').addEventListener('click', () => $('#errorsDlg').close());
$('#closeErrors2').addEventListener('click', () => $('#errorsDlg').close());
$$('#errorsDlg [data-err-tab]').forEach(b => {
  b.addEventListener('click', () => { errState.tab = b.dataset.errTab; renderErrors(); });
});
$('#errShowAck').addEventListener('change', e => { errState.showAck = e.target.checked; renderErrors(); });

$('#retryAllErrorsBtn').addEventListener('click', async () => {
  const list = errState.tab === 'export' ? errState.export : errState.index;
  const visible = errState.showAck ? list : list.filter(e => !e.acknowledged);
  if (!visible.length) return;
  if (!confirm(`Retry all ${visible.length} visible ${errState.tab === 'export' ? 'embed' : 'index'} errors?`)) return;
  const type = errState.tab === 'export' ? 'export' : 'index';
  $('#retryAllErrorsBtn').disabled = true;
  try {
    for (const e of visible) {
      await api('retry_error', { body: { id: e.id, type } });
    }
    toast(`Queued ${visible.length} for retry`);
    await loadErrors();
  } catch (err) { toast(err.message, 'err'); }
  $('#retryAllErrorsBtn').disabled = false;
});

$('#ackAllErrorsBtn').addEventListener('click', async () => {
  const list = errState.tab === 'export' ? errState.export : errState.index;
  const visible = list.filter(e => !e.acknowledged);
  if (!visible.length) { toast('Nothing to acknowledge'); return; }
  if (!confirm(`Acknowledge all ${visible.length} open ${errState.tab === 'export' ? 'embed' : 'index'} errors?`)) return;
  const type = errState.tab === 'export' ? 'export' : 'index';
  try {
    const r = await api('acknowledge_all_errors', { body: { type } });
    toast(`Acknowledged ${r.acknowledged}`);
    await loadErrors();
  } catch (err) { toast(err.message, 'err'); }
});

// ---- Live worker log panel ----
let logTimer = null;
let logLastSig = '';
function logColorize(line) {
  const esc = escapeHtml(line);
  if (/✓/.test(line))               return `<span class="ok">${esc}</span>`;
  if (/✗|FATAL|FAILED|error/i.test(line)) return `<span class="err">${esc}</span>`;
  if (/^\[[^\]]+\] (→|←|starting|idle|Worker|batch|No pending)/.test(line))
                                    return `<span class="mute">${esc}</span>`;
  return esc;
}
async function refreshLog() {
  try {
    const r = await api('worker_log', { qs: 'lines=300' });
    const lines = r.lines || [];
    const sig = lines.length + ':' + (lines[lines.length - 1] || '');
    if (sig === logLastSig) return;
    logLastSig = sig;
    const out = $('#logOutput');
    out.innerHTML = lines.map(logColorize).join('\n') || '(no log entries yet)';
    if ($('#logAutoScroll').checked) out.scrollTop = out.scrollHeight;
  } catch (e) { /* ignore polling errors */ }
}
function openLog() {
  $('#logPanel').classList.add('open');
  refreshLog();
  if ($('#logLive').checked && !logTimer) logTimer = setInterval(refreshLog, 1500);
}
function closeLog() {
  $('#logPanel').classList.remove('open');
  if (logTimer) { clearInterval(logTimer); logTimer = null; }
}
$('#logBtn').addEventListener('click', () => {
  $('#logPanel').classList.contains('open') ? closeLog() : openLog();
});
$('#logCloseBtn').addEventListener('click', closeLog);
$('#logRefreshBtn').addEventListener('click', refreshLog);
$('#logLive').addEventListener('change', e => {
  if (e.target.checked) {
    if (!logTimer) logTimer = setInterval(refreshLog, 1500);
  } else if (logTimer) {
    clearInterval(logTimer); logTimer = null;
  }
});

// ---- Updates: checked each time the page opens (the server caches it for an hour) ----
function setUpdateStatus(u) {
  const el = $('#updateStatus');
  if (!el || !u) return;
  let s = 'Version ' + u.current + '. ';
  if (u.disabled) s += 'Automatic update checks are off.';
  else if (u.error) s += 'Could not check for updates: ' + u.error;
  else if (u.available) s += 'Version ' + u.latest + ' is available.';
  else s += 'Up to date.';
  if (u.checked_at) s += ' (checked ' + new Date(u.checked_at * 1000).toLocaleString() + ')';
  el.textContent = s;
}
function showUpdateBanner(u) {
  const b = $('#updateBanner');
  if (!u || !u.available || sessionStorage.getItem('pf-update-dismissed') === u.latest) {
    b.classList.remove('show');
    return;
  }
  const text = $('#updateText');
  text.textContent = '';
  const strong = document.createElement('strong');
  strong.textContent = 'Photo Finder ' + u.latest + ' is available.';
  text.append(strong, ' You have ' + u.current + '.');
  if (u.notes) text.append(' ' + u.notes);
  if (!u.installed) text.append(' This copy runs from source: update it from the repository.');
  $('#updateBtn').style.display = u.installed ? '' : 'none';
  $('#updateBtn').disabled = false;
  $('#updateBtn').dataset.version = u.latest;
  b.classList.add('show');
}
async function checkUpdates(force) {
  try {
    const u = await api('update_check', force ? { qs: 'force=1' } : {});
    showUpdateBanner(u);
    setUpdateStatus(u);
    return u;
  } catch (e) {
    setUpdateStatus({ current: <?= json_encode(PF_VERSION) ?>, error: e.message });
  }
}
async function waitForVersion(target) {
  const until = Date.now() + 5 * 60 * 1000;
  while (Date.now() < until) {
    await new Promise(r => setTimeout(r, 2500));
    try {
      const r = await fetch('api.php?action=version', { cache: 'no-store' });
      if (r.ok && (await r.json()).version === target) { location.reload(); return; }
    } catch (e) { /* server is restarting */ }
  }
  $('#updateText').textContent = 'The update is taking longer than expected. Close this tab and open Photo Finder from the Start menu.';
}
$('#updateBtn').addEventListener('click', async () => {
  const btn = $('#updateBtn');
  const target = btn.dataset.version;
  btn.disabled = true;
  $('#updateText').textContent = 'Downloading and verifying Photo Finder ' + target + '… Windows will ask for permission to install it.';
  try {
    await api('update_install', { body: {} });
  } catch (e) {
    $('#updateText').textContent = 'Update failed: ' + e.message;
    btn.disabled = false;
    return;
  }
  btn.style.display = 'none';
  $('#updateText').textContent = 'Installing Photo Finder ' + target + '. It restarts by itself and this page reloads when it is back.';
  waitForVersion(target);
});
$('#updateDismiss').addEventListener('click', () => {
  sessionStorage.setItem('pf-update-dismissed', $('#updateBtn').dataset.version || '');
  $('#updateBanner').classList.remove('show');
});
$('#checkUpdatesBtn').addEventListener('click', async () => {
  $('#updateStatus').textContent = 'Checking…';
  sessionStorage.removeItem('pf-update-dismissed');
  await checkUpdates(true);
});

// ---- Find photos on this PC and consolidate (lib/Consolidate.php) ----
// The search and the moves run as short batches this page drives, so a big profile never
// hangs a request and Stop works between batches (search) or between files (moves).
const cs = { status: null, search: null, results: null, groups: [], files: new Map(), sel: new Set(), stop: false, busy: false };
const CS_KINDS = { photo: ['camera photo', 'camera photos'], image: ['other picture', 'other pictures'],
                   screenshot: ['screenshot', 'screenshots'], asset: ['program or web image', 'program or web images'] };

function csBytes(n) {
  if (n >= 1073741824) return (n / 1073741824).toFixed(1) + ' GB';
  if (n >= 1048576) return (n / 1048576).toFixed(1) + ' MB';
  if (n >= 1024) return Math.round(n / 1024) + ' KB';
  return n + ' bytes';
}
function csN(n, one, many) { return n.toLocaleString() + ' ' + (n === 1 ? one : (many || one + 's')); }
function csEl(tag, cls, text) {
  const e = document.createElement(tag);
  if (cls) e.className = cls;
  if (text != null) e.textContent = text;
  return e;
}
function csWhen(ts) { return ts ? new Date(ts * 1000).toLocaleString() : ''; }
function csButton(text, onClick, cls) {
  const b = csEl('button', cls || null, text);
  b.type = 'button';
  b.addEventListener('click', onClick);
  return b;
}
function csStep(step) {
  $$('#consolDlg section[data-step]').forEach(s => { s.hidden = s.dataset.step !== step; });
  $('#consolFoot').hidden = step !== 'review';
  $('#consolDlg').dataset.step = step;
}
function csBar(wrap, bar, pct) {
  pct = Math.max(0, Math.min(100, Math.round(pct)));
  $(bar).style.width = pct + '%';
  $(wrap).setAttribute('aria-valuenow', String(pct));
}

async function openConsol() {
  if (!$('#consolDlg').open) $('#consolDlg').showModal();
  if (cs.busy) return;              // a search or a move is still running: just show it
  csStep('start');
  $('#consolStartInfo').textContent = 'Checking where your folders are…';
  $('#consolSearchBtn').disabled = true;
  try {
    const s = await api('consolidate_status');
    cs.status = s;
    cs.search = s.search;
    if (s.target) $('#consolTarget').value = s.target;
    $('#consolDrivesList').textContent = s.drives.length ? '(' + s.drives.join(', ') + ', outside the folders above)' : '(outside the folders above)';
    $('#consolStartInfo').textContent = 'Photos you choose are gathered into ' + (s.target || 'your first photo folder')
      + '. You can pick another folder before anything moves.' + (s.test_mode ? ' (Test mode: searching a test profile.)' : '');
    const last = s.search;
    $('#consolResumeBtn').hidden = !last;
    if (last) $('#consolResumeBtn').textContent = last.status === 'running' ? 'Continue the last search' : 'Review the last search';
    csRenderRuns(s.runs || []);
  } catch (e) {
    $('#consolStartInfo').textContent = e.message;
  } finally {
    $('#consolSearchBtn').disabled = false;
  }
}

function csRenderRuns(runs) {
  const box = $('#consolRuns');
  box.textContent = '';
  if (!runs.length) return;
  box.appendChild(csEl('h3', null, 'Earlier consolidations'));
  runs.forEach(r => {
    const c = r.counts;
    const row = csEl('div', 'cs-run');
    let text = csWhen(r.started_at) + ': ' + csN(c.moved + c.undone + c.undo_failed, 'picture') + ' moved into ' + r.target;
    if (r.state === 'undone') text += '. Undone' + (c.undo_failed ? ` (${c.undo_failed} could not be put back)` : '') + '.';
    else if (r.state === 'running') text += ' (not finished)';
    else if (r.state === 'undoing') text += ' (undo not finished)';
    row.appendChild(csEl('span', 'cs-run-text', text));
    row.appendChild(csButton('Details', () => csShowRun(r.run_id)));
    if (r.state === 'running') row.appendChild(csButton('Continue', () => csRunMoves(r.run_id)));
    if ((r.state === 'done' && c.moved > 0) || r.state === 'undoing') row.appendChild(csButton(r.state === 'undoing' ? 'Continue undo' : 'Undo', () => csUndo(r.run_id, r.state === 'undoing')));
    box.appendChild(row);
  });
}

async function csShowRun(runId) {
  try { csRenderDone(await api('consolidate_run', { qs: 'run_id=' + encodeURIComponent(runId) })); }
  catch (e) { toast(e.message, 'err'); }
}

async function csSearch(resumeId) {
  cs.stop = false;
  cs.busy = true;
  csStep('searching');
  $('#consolSearchCancel').disabled = false;
  $('#consolSearchText').textContent = 'Starting…';
  $('#consolSearchSub').textContent = '';
  csBar('#consolSearchBarWrap', '#consolSearchBar', 0);
  try {
    let p = resumeId
      ? await api('consolidate_search_tick', { body: { id: resumeId } })
      : await api('consolidate_search_start', { body: { drives: $('#consolDrives').checked } });
    while (p.status === 'running') {
      csShowSearch(p);
      if (cs.stop) { p = await api('consolidate_search_cancel', { body: { id: p.id } }); break; }
      p = await api('consolidate_search_tick', { body: { id: p.id } });
    }
    cs.search = p;
    await csLoadResults(p.id);
  } catch (e) {
    toast(e.message, 'err', 6000);
    csStep('start');
  } finally {
    cs.busy = false;
  }
}

function csShowSearch(p) {
  const total = p.dirs_done + p.dirs_queued;
  csBar('#consolSearchBarWrap', '#consolSearchBar', total ? 100 * p.dirs_done / total : 0);
  $('#consolSearchText').textContent = cs.stop ? 'Stopping…'
    : `Searched ${csN(p.dirs_done, 'folder')}, ${p.dirs_queued.toLocaleString()} to go. Found ${csN(p.images, 'picture')} so far (${p.elapsed} s).`;
  $('#consolSearchSub').textContent = p.current ? 'Now in ' + p.current : '';
}

async function csLoadResults(id) {
  const r = await api('consolidate_results', { qs: 'id=' + encodeURIComponent(id) });
  cs.results = r;
  cs.groups = r.groups;
  cs.files = new Map();
  cs.sel = new Set();
  r.groups.forEach((g, gi) => g.files.forEach(f => {
    f.g = gi;
    cs.files.set(f.i, f);
    if (f.d) cs.sel.add(f.i);
  }));
  if (!$('#consolTarget').value && r.target) $('#consolTarget').value = r.target;
  $('#consolFilter').value = 'all';
  csStep('review');
  csRenderReview();
}

function csRenderReview() {
  const r = cs.results, t = r.totals, s = r.search;
  const sum = $('#consolSummary');
  sum.textContent = '';
  if (!t.files) {
    sum.appendChild(csEl('p', 'cs-lead', `No pictures were found outside your photo library. Searched ${csN(s.dirs_done, 'folder')} in ${s.elapsed} s.`));
  } else {
    const kinds = Object.entries(CS_KINDS).filter(([k]) => t.mix[k]).map(([k, [one, many]]) => csN(t.mix[k], one, many));
    sum.appendChild(csEl('p', 'cs-lead', `Found ${csN(t.files, 'picture')} (${csBytes(t.size)}) in ${csN(t.groups, 'group')}: ${kinds.join(', ')}. Searched ${csN(s.dirs_done, 'folder')} in ${s.elapsed} s.`));
    sum.appendChild(csEl('p', 'cs-lead', t.preselected_files
      ? `Ticked to start with: ${csN(t.preselected_files, 'picture')} (${csBytes(t.preselected_size)}) in ${csN(t.preselected_groups, 'folder')}. Only folders on your Desktop, in Downloads, Documents, Pictures or OneDrive that hold mostly camera photos start ticked; the others say why not.`
      : 'Nothing is ticked to start with: no folder in your usual photo places holds mostly camera photos. Each folder says why; tick what you want to move.'));
  }
  if (s.status === 'cancelled') sum.appendChild(csEl('p', 'cg-reason', `The search was stopped before it finished: ${csN(s.unsearched, 'folder')} not searched.`));
  csRenderGroups();
  $('#consolSkippedN').textContent = r.skipped_count.toLocaleString();
  const list = $('#consolSkippedList');
  list.textContent = '';
  r.skipped.forEach(k => {
    list.appendChild(csEl('div', 'cs-skip-reason', `${k.reason} (${k.count})`));
    k.paths.forEach(p => list.appendChild(csEl('div', 'cs-skip-path', p)));
    if (k.count > k.paths.length) list.appendChild(csEl('div', 'cs-skip-path', `…and ${k.count - k.paths.length} more`));
  });
  if (r.hidden) list.appendChild(csEl('div', 'cs-skip-reason', `${csN(r.hidden, 'hidden or system picture')} left alone`));
  csUpdateMoveBtn();
}

/** What a group's checkbox ticks: everything movable except small program or web images. */
function csGroupPick(f) { return !f.x && f.k !== 'asset'; }

function csGroupState(g) {
  const pick = g.files.filter(csGroupPick);
  const picked = pick.filter(f => cs.sel.has(f.i)).length;
  const ticked = g.files.filter(f => cs.sel.has(f.i)).length;
  return { all: pick.length > 0 && picked === pick.length, some: ticked > 0, ticked, pick: pick.length };
}

function csRenderGroups() {
  const box = $('#consolGroups');
  box.textContent = '';
  const filter = $('#consolFilter').value;
  const frag = document.createDocumentFragment();
  let shown = 0;
  cs.groups.forEach((g, gi) => {
    const st = csGroupState(g);
    if ((filter === 'sel' && !st.some) || (filter === 'unsel' && st.some)) return;
    shown++;
    frag.appendChild(csGroupEl(g, gi, st));
  });
  if (!shown && cs.groups.length) frag.appendChild(csEl('div', 'err-empty', 'No folders match this filter.'));
  box.appendChild(frag);
}

function csCountText(g, st) {
  return `${csN(g.count, 'file')} · ${csBytes(g.size)}` + (st.ticked ? ` · ${st.ticked.toLocaleString()} ticked` : '');
}

function csGroupEl(g, gi, st) {
  const el = csEl('div', 'cg');
  el.dataset.g = gi;
  const row = csEl('div', 'cg-row');
  const cb = document.createElement('input');
  cb.type = 'checkbox';
  cb.id = 'cg' + gi;
  cb.checked = st.all;
  cb.indeterminate = !st.all && st.some;
  cb.disabled = st.pick === 0;
  cb.setAttribute('aria-describedby', 'cgm' + gi);
  cb.addEventListener('change', () => csToggleGroup(gi, cb.checked));
  const lab = csEl('label', 'cg-name');
  lab.htmlFor = cb.id;
  lab.title = g.dir;
  lab.appendChild(csEl('span', 'cg-root', g.root));
  if (g.rel) lab.append(' › ' + g.rel.split('/').join(' › '));
  if (g.bucket === 'screenshots') lab.append(' (screenshots)');
  const exp = csButton('Show files', () => csToggleFiles(gi, exp));
  exp.setAttribute('aria-expanded', 'false');
  exp.setAttribute('aria-controls', 'cgf' + gi);
  row.append(cb, lab, csEl('span', 'cg-count', csCountText(g, st)), exp);
  el.appendChild(row);
  const meta = csEl('div', 'cg-meta');
  meta.id = 'cgm' + gi;
  Object.entries(CS_KINDS).forEach(([k, [one, many]]) => { if (g.mix[k]) meta.appendChild(csEl('span', 'chip', csN(g.mix[k], one, many))); });
  if (g.excluded) meta.appendChild(csEl('span', 'chip', g.excluded + ' cannot be moved'));
  if (g.reason) meta.appendChild(csEl('span', 'cg-reason', (g.caution ? 'Caution: ' : 'Not ticked: ') + g.reason));
  g.notes.forEach(n => meta.appendChild(csEl('span', 'cg-note', n)));
  el.appendChild(meta);
  if (g.samples.length) {
    const th = csEl('div', 'cg-thumbs');
    g.samples.forEach(id => {
      const img = document.createElement('img');
      img.loading = 'lazy';
      img.alt = '';
      img.src = 'api.php?action=consolidate_thumb&id=' + id;
      img.addEventListener('error', () => img.remove());
      th.appendChild(img);
    });
    el.appendChild(th);
  }
  const files = csEl('div', 'cg-files');
  files.id = 'cgf' + gi;
  files.hidden = true;
  el.appendChild(files);
  return el;
}

function csSyncGroup(gi) {
  const el = document.querySelector(`#consolGroups .cg[data-g="${gi}"]`);
  if (!el) return;
  const g = cs.groups[gi], st = csGroupState(g);
  const cb = el.querySelector('.cg-row input');
  cb.checked = st.all;
  cb.indeterminate = !st.all && st.some;
  el.querySelector('.cg-count').textContent = csCountText(g, st);
  el.querySelectorAll('.cf input').forEach(i => { i.checked = cs.sel.has(+i.dataset.f); });
}

function csToggleGroup(gi, on) {
  cs.groups[gi].files.forEach(f => {
    if (!on) cs.sel.delete(f.i);
    else if (csGroupPick(f)) cs.sel.add(f.i);
  });
  csSyncGroup(gi);
  csUpdateMoveBtn();
}

function csToggleFiles(gi, btn) {
  const box = $('#cgf' + gi);
  const open = box.hidden;
  if (open && !box.childElementCount) csRenderFiles(gi, box);
  box.hidden = !open;
  btn.setAttribute('aria-expanded', String(open));
  btn.textContent = open ? 'Hide files' : 'Show files';
}

function csRenderFiles(gi, box) {
  const frag = document.createDocumentFragment();
  cs.groups[gi].files.forEach(f => {
    const lab = csEl('label', 'cf');
    const cb = document.createElement('input');
    cb.type = 'checkbox';
    cb.dataset.f = f.i;
    cb.checked = cs.sel.has(f.i);
    cb.disabled = !!f.x;
    cb.addEventListener('change', () => {
      if (cb.checked) cs.sel.add(f.i); else cs.sel.delete(f.i);
      csSyncGroup(gi);
      csUpdateMoveBtn();
    });
    lab.append(cb, csEl('span', 'cf-name', f.n));
    lab.appendChild(csEl('span', 'cf-info', `${csBytes(f.s)} · ${(CS_KINDS[f.k] || [f.k])[0]} (${f.b})` + (f.w ? ` · ${f.w}×${f.h}` : '')));
    if (f.c) lab.appendChild(csEl('span', 'badge', 'only in the cloud'));
    if (f.x) lab.appendChild(csEl('span', 'badge warn', f.x));
    frag.appendChild(lab);
  });
  box.appendChild(frag);
}

function csUpdateMoveBtn() {
  let n = 0, b = 0;
  cs.sel.forEach(i => { const f = cs.files.get(i); if (f) { n++; b += f.s; } });
  const btn = $('#consolMoveBtn');
  btn.textContent = n ? `Move ${csN(n, 'picture')} (${csBytes(b)})` : 'Move selected';
  btn.disabled = n === 0;
}

function csTickAll(on) {
  const filter = $('#consolFilter').value;
  cs.groups.forEach(g => {
    const st = csGroupState(g);
    if ((filter === 'sel' && !st.some) || (filter === 'unsel' && st.some)) return;
    g.files.forEach(f => {
      if (!on) cs.sel.delete(f.i);
      else if (csGroupPick(f) && !g.caution) cs.sel.add(f.i);   // caution groups only by hand
    });
  });
  csRenderGroups();
  csUpdateMoveBtn();
}

async function csMove() {
  const ids = [...cs.sel];
  if (!ids.length) return;
  const target = $('#consolTarget').value.trim();
  if (!target) { toast('Choose the folder to move them into.', 'err'); $('#consolTarget').focus(); return; }
  if (!confirm(`Move ${csN(ids.length, 'picture')} into\n${target}?\n\nEach one goes into a "From Desktop", "From Downloads", ... folder there that keeps its original folder names. Nothing is overwritten, copies already in the library are skipped, and you can undo this afterwards.`)) return;
  try {
    const p = await api('consolidate_start', { body: { search_id: cs.results.search.id, target, ids } });
    await csRunMoves(p.run_id);
  } catch (e) {
    toast(e.message, 'err', 6000);
  }
}

async function csRunMoves(runId) {
  cs.busy = true;
  cs.stop = false;
  csStep('moving');
  $('#consolMoveTitle').textContent = 'Moving…';
  $('#consolMoveCancel').hidden = false;
  $('#consolMoveCancel').disabled = false;
  $('#consolMoveText').textContent = 'Checking what is already in your library…';
  $('#consolMoveSub').textContent = '';
  csBar('#consolMoveBarWrap', '#consolMoveBar', 0);
  try {
    let p = await api('consolidate_tick', { body: { run_id: runId } });
    while (!p.finished) {
      csShowMoves(p);
      if (cs.stop) { await api('consolidate_cancel', { body: { run_id: runId } }); break; }
      p = await api('consolidate_tick', { body: { run_id: runId } });
    }
    $('#consolMoveCancel').disabled = true;
    $('#consolMoveText').textContent = 'Adding the moved pictures to your library…';
    const sum = await api('consolidate_finish', { body: { run_id: runId } });
    csRenderDone(sum);
    if (sum.scan) refreshStats();
  } catch (e) {
    toast(e.message, 'err', 8000);
    $('#consolMoveText').textContent = 'Stopped by an error: ' + e.message + ' Open this dialog again to continue or undo.';
  } finally {
    cs.busy = false;
  }
}

function csShowMoves(p) {
  const c = p.counts, done = c.total - c.queued;
  csBar('#consolMoveBarWrap', '#consolMoveBar', c.total ? 100 * done / c.total : 0);
  if (!p.prepared) return;
  $('#consolMoveText').textContent = cs.stop ? 'Stopping after this file…'
    : `${done.toLocaleString()} of ${c.total.toLocaleString()} done: ${c.moved.toLocaleString()} moved, ${c.duplicate.toLocaleString()} already in the library, ${c.failed.toLocaleString()} could not be moved.`;
}

async function csUndo(runId, resume) {
  if (!resume && !confirm('Put every picture from this consolidation back where it came from?')) return;
  cs.busy = true;
  csStep('moving');
  $('#consolMoveTitle').textContent = 'Putting pictures back…';
  $('#consolMoveCancel').hidden = true;
  $('#consolMoveText').textContent = 'Starting…';
  $('#consolMoveSub').textContent = '';
  csBar('#consolMoveBarWrap', '#consolMoveBar', 0);
  try {
    let p;
    do {
      p = await api('consolidate_undo_tick', { body: { run_id: runId } });
      const c = p.counts, all = c.moved + c.undone + c.undo_failed;
      csBar('#consolMoveBarWrap', '#consolMoveBar', all ? 100 * (c.undone + c.undo_failed) / all : 100);
      $('#consolMoveText').textContent = `${c.undone.toLocaleString()} of ${all.toLocaleString()} put back` + (c.undo_failed ? `, ${c.undo_failed} could not be` : '') + '.';
    } while (!p.undo_finished);
    csRenderDone(p);
    refreshStats();
  } catch (e) {
    toast(e.message, 'err', 8000);
    $('#consolMoveText').textContent = 'Stopped by an error: ' + e.message + ' Open this dialog again to continue.';
  } finally {
    cs.busy = false;
  }
}

function csList(title, items, line, cls) {
  const box = csEl('div');
  box.appendChild(csEl('h3', cls || null, title));
  const ul = csEl('ul', 'cs-list');
  items.slice(0, 300).forEach(it => ul.appendChild(csEl('li', null, line(it))));
  if (items.length > 300) ul.appendChild(csEl('li', null, `…and ${items.length - 300} more`));
  box.appendChild(ul);
  return box;
}

function csRenderDone(s) {
  csStep('done');
  const box = $('#consolDone');
  box.textContent = '';
  const c = s.counts;
  const undone = s.state === 'undone' || s.state === 'undoing';
  if (undone) {
    box.appendChild(csEl('h3', null, s.state === 'undone' ? 'Undone' : 'Undo not finished'));
    box.appendChild(csEl('p', 'cs-lead', `${csN(c.undone, 'picture')} put back where ${c.undone === 1 ? 'it' : 'they'} came from.`
      + (s.undone_at ? ' (' + csWhen(s.undone_at) + ')' : '')));
    if (s.undo_failed_list.length) box.appendChild(csList(`${csN(s.undo_failed_list.length, 'picture')} could not be put back`, s.undo_failed_list,
      it => `${it.path}: ${it.reason} (it is at ${it.now_at})`, 'cs-err'));
  } else {
    box.appendChild(csEl('h3', null, c.cancelled ? 'Stopped' : (s.state === 'running' ? 'Not finished' : 'Done')));
    box.appendChild(csEl('p', 'cs-lead', `Moved ${csN(c.moved, 'picture')} (${csBytes(c.bytes_moved)}) into ${s.target}.` + (s.started_at ? ' (' + csWhen(s.started_at) + ')' : '')));
    if (s.added_photo_dir) box.appendChild(csEl('p', null, `${s.target} was added to your photo folders.`));
    if (s.scan) {
      const p = csEl('p', null, `${csN(s.scan.new_files, 'new photo')} added to the index, waiting to be described. `);
      p.appendChild(csButton('Start indexing', () => { $('#consolDlg').close(); startIndexing(); }));
      box.appendChild(p);
    }
    if (c.cancelled) box.appendChild(csEl('p', 'cg-reason', `${csN(c.cancelled, 'picture')} not moved because you stopped.`));
    if (s.failed_list.length) box.appendChild(csList(`${csN(s.failed_list.length, 'picture')} could not be moved`, s.failed_list, it => `${it.path}: ${it.reason}`, 'cs-err'));
    if (s.duplicates.length) box.appendChild(csList(`${csN(s.duplicates.length, 'picture')} skipped: an exact copy is already in the library (left where ${s.duplicates.length === 1 ? 'it is' : 'they are'})`,
      s.duplicates, it => `${it.path} = ${it.same_as}`));
  }
  const acts = csEl('div', 'cs-actions');
  if (s.state === 'done' && c.moved > 0) acts.appendChild(csButton('Undo this consolidation', () => csUndo(s.run_id)));
  if (s.state === 'undoing') acts.appendChild(csButton('Continue undo', () => csUndo(s.run_id, true)));
  if (s.state === 'running') acts.appendChild(csButton('Continue moving', () => csRunMoves(s.run_id)));
  acts.appendChild(csButton('Back', () => openConsol()));
  acts.appendChild(csButton('Close', () => $('#consolDlg').close(), 'primary'));
  box.appendChild(acts);
}

$('#consolidateBtn').addEventListener('click', openConsol);
$('#consolFromSettings').addEventListener('click', () => { $('#settingsDlg').close(); openConsol(); });
$('#consolClose').addEventListener('click', () => $('#consolDlg').close());
$('#consolSearchBtn').addEventListener('click', () => csSearch());
$('#consolResumeBtn').addEventListener('click', () => {
  const s = cs.search;
  if (!s) return;
  if (s.status === 'running') csSearch(s.id);
  else csLoadResults(s.id).catch(e => toast(e.message, 'err'));
});
$('#consolSearchCancel').addEventListener('click', () => {
  cs.stop = true;
  $('#consolSearchCancel').disabled = true;
  $('#consolSearchText').textContent = 'Stopping…';
});
$('#consolMoveCancel').addEventListener('click', () => {
  cs.stop = true;
  $('#consolMoveCancel').disabled = true;
  $('#consolMoveText').textContent = 'Stopping after this file…';
});
$('#consolFilter').addEventListener('change', csRenderGroups);
$('#consolAll').addEventListener('click', () => csTickAll(true));
$('#consolNone').addEventListener('click', () => csTickAll(false));
$('#consolMoveBtn').addEventListener('click', csMove);
$('#consolNewSearch').addEventListener('click', () => openConsol());
// ---- end of Find photos on this PC ----

refreshStats().then(() => doSearch());
checkUpdates(false);
checkProviderSetup();

// ---- Clean up: review blurry, badly exposed and duplicate photos ----
// Analysis runs on the server from the thumbnails (cleanup_analyze, no AI). Deleting uses the
// existing delete_files action, which moves files to the Recycle Bin. Nothing is pre-selected.
const CU_PAGE = 120;        // cards per page (Blurry, Exposure)
const CU_GROUP_PAGE = 40;   // groups per page (Duplicates)
const CU_TABS = ['blurry', 'exposure', 'duplicates', 'small', 'originals'];
const cu = {
  tab: 'blurry',
  cfg: { blur_default: 40, blur_min: 10, blur_max: 150, dup_default: 4, batch: 150 },
  status: null,
  lists: { blurry: [], exposure: [], duplicates: [], small: [], originals: [] },   // from the server (duplicates = groups)
  view: { blurry: [], exposure: [], duplicates: [], small: [], originals: [] },    // what the current filters show
  sel: { blurry: new Set(), exposure: new Set(), duplicates: new Set(), small: new Set(), originals: new Set() },
  page: { blurry: 0, exposure: 0, duplicates: 0, small: 0, originals: 0 },
  loaded: false, analysing: false, stop: false, busy: false,
  armTimer: null, unkeepArmed: false, lbSaved: null,
};

function cuFmtSize(b) {
  if (!b) return '';
  if (b >= 1048576) return (b / 1048576).toFixed(1) + ' MB';
  return Math.max(1, Math.round(b / 1024)) + ' KB';
}
function cuBase(p) { return String(p || '').split(/[\\/]/).pop(); }
function cuFolder(p) { const a = String(p || '').split(/[\\/]/); return a.length > 1 ? a[a.length - 2] : ''; }
function cuPlural(n, one, many) { return Number(n).toLocaleString() + ' ' + (n === 1 ? one : (many || one + 's')); }
function cuDescribedKeys(r) { return Object.keys(r.described || {}); }

function cuSetStatus(s) {
  if (!s) return;
  cu.status = s;
  const el = $('#cuStatus');
  el.textContent = '';
  const strong = document.createElement('strong');
  if (s.remaining > 0) {
    strong.textContent = `${s.analyzed.toLocaleString()} of ${s.total.toLocaleString()} photos analysed.`;
    el.append(strong, ' The lists below only cover analysed photos.');
  } else {
    strong.textContent = `${s.total.toLocaleString()} photos analysed.`;
    el.append(strong);
  }
  if (s.no_thumbnail) el.append(` ${cuPlural(s.no_thumbnail, 'photo has', 'photos have')} no thumbnail yet and ${s.no_thumbnail === 1 ? 'was' : 'were'} skipped.`);
  el.append(' Measured on this PC from the thumbnails: no AI, no cost.');
  $('#cuAnalyzeBtn').hidden = !(s.remaining > 0);
  $('#cuAnalyzeBtn').textContent = `Analyse ${s.remaining.toLocaleString()} more`;
  $('#cuKeptTxt').textContent = s.kept ? `${cuPlural(s.kept, 'photo is', 'photos are')} marked Keep and hidden from Clean up.` : '';
  $('#cuUnkeepBtn').hidden = !s.kept;
}

async function cuOpen() {
  $('#cleanupDlg').showModal();
  try {
    const r = await api('cleanup_status');
    Object.assign(cu.cfg, r.config || {});
    const range = $('#cuBlurRange');
    range.min = cu.cfg.blur_min; range.max = cu.cfg.blur_max;
    if (!cu.loaded) range.value = cu.cfg.blur_default;
    cuSetStatus(r.status);
    if (r.status.remaining > 0) await cuAnalyze();
    else await cuLoadAll();
  } catch (e) { toast(e.message, 'err'); }
}

async function cuAnalyze() {
  if (cu.analysing) return;
  cu.analysing = true; cu.stop = false;
  $('#cuProgress').hidden = false;
  $('#cuAnalyzeBtn').disabled = true;
  try {
    while (!cu.stop) {
      const r = await api('cleanup_analyze', { body: { limit: cu.cfg.batch || 150 } });
      cuSetStatus(r);
      $('#cuProg').max = r.total || 1;
      $('#cuProg').value = r.analyzed;
      $('#cuProgTxt').textContent = `Analysing… ${r.analyzed.toLocaleString()} of ${r.total.toLocaleString()} photos`;
      if (!r.processed || !r.remaining) break;
    }
  } catch (e) { toast(e.message, 'err', 6000); }
  cu.analysing = false;
  $('#cuProgress').hidden = true;
  $('#cuAnalyzeBtn').disabled = false;
  if ($('#cleanupDlg').open) await cuLoadAll();
}

async function cuLoad(kind) {
  const qs = 'kind=' + kind + (kind === 'duplicates' ? '&dist=' + encodeURIComponent($('#cuDupMode').value) : '');
  const r = await api('cleanup_list', { qs });
  cu.lists[kind] = kind === 'duplicates' ? (r.groups || []) : (r.items || []);
  if (r.status) cuSetStatus(r.status);
  cuFilter(kind);
}

async function cuLoadAll() {
  $('#cuBody').innerHTML = '<div class="cu-empty">Loading…</div>';
  try {
    await Promise.all(CU_TABS.map(cuLoad));
    cu.loaded = true;
  } catch (e) { toast(e.message, 'err', 6000); }
  cuRender();
}

/** Apply the tab's filters, keep the selection to what is still listed, clamp the page. */
function cuFilter(kind) {
  if (kind === 'blurry') {
    const t = +$('#cuBlurRange').value;
    const ai = $('#cuBlurAi').checked;
    cu.view.blurry = cu.lists.blurry.filter(r => (r.pixel_blur && r.sharpness < t) || (ai && cuDescribedKeys(r).length));
    const pix = cu.lists.blurry.filter(r => r.pixel_blur && r.sharpness < t).length;
    $('#cuBlurVal').textContent = `sharpness below ${t}: ${cuPlural(pix, 'photo')}`;
  } else if (kind === 'small') {
    const side = +$('#cuSmallSide').value;
    cu.view.small = cu.lists.small.filter(r => Math.max(r.width, r.height) < side);
  } else {
    cu.view[kind] = cu.lists[kind];
  }
  const ids = new Set(cuIds(kind));
  cu.sel[kind].forEach(id => { if (!ids.has(id)) cu.sel[kind].delete(id); });
  cu.page[kind] = Math.min(cu.page[kind], Math.max(0, cuPages(kind) - 1));
  const count = kind === 'duplicates' ? cu.view.duplicates.length : cu.view[kind].length;
  $('#cuCount' + kind[0].toUpperCase() + kind.slice(1)).textContent = count.toLocaleString();
}

function cuIds(kind) {
  if (kind === 'duplicates') return cu.view.duplicates.flatMap(g => g.members.map(m => m.id));
  return cu.view[kind].map(r => r.id);
}
function cuPages(kind) {
  const n = cu.view[kind].length;
  return Math.max(1, Math.ceil(n / (kind === 'duplicates' ? CU_GROUP_PAGE : CU_PAGE)));
}

function cuChip(text, cls) {
  const c = document.createElement('span');
  c.className = 'cu-chip' + (cls ? ' ' + cls : '');
  c.textContent = text;
  return c;
}

const CU_REL = { best: 'Best copy', exact: 'Exact copy', smaller: 'Smaller copy', same: 'Same picture, other file', similar: 'Similar shot' };

function cuCard(r, kind, pageItems, idx) {
  const card = document.createElement('div');
  const sel = cu.sel[kind].has(r.id);
  card.className = 'cu-card' + (sel ? ' selected' : '') + (r.best ? ' best' : '');
  card.dataset.id = r.id;
  const name = cuBase(r.path);

  const thumb = document.createElement('button');
  thumb.type = 'button';
  thumb.className = 'cu-thumb';
  thumb.setAttribute('aria-label', 'Open ' + name);
  thumb.title = 'Open full size';
  const img = document.createElement('img');
  img.loading = 'lazy';
  img.alt = '';
  img.src = 'thumb.php?id=' + encodeURIComponent(r.id);
  thumb.appendChild(img);
  thumb.addEventListener('click', () => cuOpenLightbox(pageItems, idx));

  const meta = document.createElement('div');
  meta.className = 'cu-meta';
  const pick = document.createElement('label');
  pick.className = 'cu-pick';
  const cb = document.createElement('input');
  cb.type = 'checkbox';
  cb.checked = sel;
  cb.setAttribute('aria-label', 'Select ' + name);
  cb.addEventListener('change', () => cuToggle(r.id, cb.checked));
  pick.append(cb, 'Select');

  const chips = document.createElement('div');
  chips.className = 'cu-chips';
  if (kind === 'blurry') {
    const t = +$('#cuBlurRange').value;
    chips.appendChild(cuChip((r.pixel_blur && r.sharpness < t ? 'Soft: sharpness ' : 'Sharpness ') + Math.round(r.sharpness)));
    const d = r.described || {};
    if (d.blurry) chips.appendChild(cuChip('AI: "' + d.blurry + '"', 'ai'));
    if (d.lowres) chips.appendChild(cuChip('AI: "' + d.lowres + '"', 'ai'));
  } else if (kind === 'exposure') {
    (r.problems || []).forEach(p => chips.appendChild(cuChip(p.text)));
    Object.values(r.described || {}).forEach(ph => chips.appendChild(cuChip('AI: "' + ph + '"', 'ai')));
  } else if (kind === 'originals') {
    const of = r.replaced_by ? '“' + r.replaced_by.name + '”' : '';
    chips.appendChild(cuChip(r.kept_original ? (of ? 'Kept original, replaced by ' + of : 'Kept original') : (of ? 'Version of ' + of : 'Version')));
  } else if (kind === 'small') {
    chips.appendChild(cuChip('Small: ' + (r.width * r.height / 1e6).toFixed(r.width * r.height < 1e6 ? 2 : 1) + ' megapixels'));
  } else {
    chips.appendChild(cuChip(CU_REL[r.relation] || r.relation, r.best ? 'best' : ''));
    if (r.media === 'video') chips.appendChild(cuChip('▶ Video' + (r.duration ? ', ' + fmtDuration(r.duration) : '')));
    if (r.cleanup_keep) chips.appendChild(cuChip('Kept', 'kept'));
  }

  const nm = document.createElement('div');
  nm.className = 'cu-name';
  nm.textContent = name;
  nm.title = r.path;
  const sub = document.createElement('div');
  const bits = [];
  if (r.width && r.height) bits.push(r.width + '×' + r.height);
  if (r.size) bits.push(cuFmtSize(r.size));
  if (r.taken_at) bits.push(String(r.taken_at).slice(0, 10));
  sub.textContent = bits.join(' · ');
  const folder = document.createElement('div');
  folder.className = 'cu-path';
  folder.textContent = cuFolder(r.path);
  folder.title = r.path;
  meta.append(pick, chips, nm, sub, folder);
  if (kind === 'blurry') {
    const fix = document.createElement('button');
    fix.type = 'button';
    fix.className = 'cu-fix';
    fix.textContent = 'Fix blur…';
    fix.setAttribute('aria-label', 'Fix blur: make a sharper copy of ' + name);
    fix.addEventListener('click', () => dbOpen(r));
    meta.appendChild(fix);
  } else if (kind === 'small') {
    const enl = document.createElement('button');
    enl.type = 'button';
    enl.className = 'cu-fix';
    enl.textContent = 'Enlarge…';
    enl.setAttribute('aria-label', 'Enlarge: make a larger, sharper copy of ' + name);
    enl.addEventListener('click', () => dbOpen(r, 'enlarge'));
    meta.appendChild(enl);
  }
  card.append(thumb, meta);
  return card;
}

function cuRender() {
  const kind = cu.tab;
  const body = $('#cuBody');
  body.innerHTML = '';
  body.setAttribute('aria-labelledby', 'cuTab' + kind[0].toUpperCase() + kind.slice(1));
  const list = cu.view[kind];
  if (!cu.loaded) {
    body.innerHTML = '<div class="cu-empty">Loading…</div>';
  } else if (!list.length) {
    const empty = {
      blurry: 'No blurry photos at this sensitivity.',
      exposure: 'No photos that are too dark, too bright or blank.',
      duplicates: 'No duplicates found.',
      small: `No photos smaller than ${$('#cuSmallSide').value} px on the long side.`,
      originals: 'Nothing here: the versions Fix blur, Enlarge and batches save, and the originals "Replace the original" keeps, are listed here.',
    }[kind];
    body.innerHTML = '<div class="cu-empty"></div>';
    body.firstChild.textContent = empty + (cu.status && cu.status.remaining ? ' Some photos are not analysed yet.' : '');
  } else if (kind === 'duplicates') {
    const start = cu.page.duplicates * CU_GROUP_PAGE;
    const groups = list.slice(start, start + CU_GROUP_PAGE);
    const pageItems = groups.flatMap(g => g.members);
    let idx = 0;
    groups.forEach(g => {
      const box = document.createElement('section');
      box.className = 'cu-group';
      const head = document.createElement('div');
      head.className = 'cu-group-head';
      const title = document.createElement('strong');
      const isVid = g.members[0].media === 'video';
      title.textContent = isVid ? 'Exact copies of a video' : { exact: 'Exact copies', copies: 'Copies of the same photo', similar: 'Similar shots' }[g.kind] || 'Duplicates';
      const muted = document.createElement('span');
      muted.className = 'muted';
      muted.textContent = cuPlural(g.members.length, isVid ? 'video' : 'photo') + ' · best copy: ' + cuBase(g.members[0].path);
      head.append(title, muted);
      const grid = document.createElement('div');
      grid.className = 'cu-grid';
      g.members.forEach(m => grid.appendChild(cuCard(m, kind, pageItems, idx++)));
      box.append(head, grid);
      body.appendChild(box);
    });
  } else {
    const start = cu.page[kind] * CU_PAGE;
    const items = list.slice(start, start + CU_PAGE);
    if (kind === 'blurry') {
      const p = document.createElement('p');
      p.className = 'cu-explain';
      p.textContent = 'Sharpness is measured on the thumbnail: lower is softer. The AI saw each photo at full size, so photos it described as blurry are listed even when the thumbnail looks sharp.';
      body.appendChild(p);
    } else if (kind === 'small') {
      const p = document.createElement('p');
      p.className = 'cu-explain';
      p.textContent = 'Small photos, smallest first: often pictures from old phones and cameras. Enlarge makes a 2× or 4× version on this PC (free) and, if you ask, one redrawn by cloud AI, saves each next to the original and shows them side by side.';
      body.appendChild(p);
    }
    const grid = document.createElement('div');
    grid.className = 'cu-grid';
    items.forEach((r, i) => grid.appendChild(cuCard(r, kind, items, i)));
    body.appendChild(grid);
  }
  const pages = cuPages(kind);
  $('#cuPager').hidden = pages <= 1;
  const total = kind === 'duplicates' ? cuPlural(list.length, 'group') : cuPlural(list.length, 'photo');
  $('#cuPageTxt').textContent = `Page ${cu.page[kind] + 1} of ${pages} (${total})`;
  $('#cuPrev').disabled = cu.page[kind] <= 0;
  $('#cuNext').disabled = cu.page[kind] >= pages - 1;
  cuUpdateSelBar();
}

function cuUpdateSelBar() {
  const n = cu.sel[cu.tab].size;
  $('#cuSelCount').textContent = n.toLocaleString() + ' selected';
  $('#cuKeepBtn').disabled = !n || cu.busy;
  $('#cuFixSelBtn').hidden = cu.tab === 'duplicates' || cu.tab === 'originals';
  $('#cuFixSelBtn').disabled = !n || cu.busy;
  $('#cuDeleteBtn').disabled = !n || cu.busy;
  const all = cu.tab === 'duplicates' ? cuSelectable('all').length : cu.view[cu.tab].length;
  $('#cuSelAll').textContent = cu.tab === 'duplicates' ? `Select all but the best copies (${all.toLocaleString()})` : `Select all (${all.toLocaleString()})`;
  $('#cuSelAll').disabled = !all || cu.busy;
  $('#cuSelNone').disabled = !n || cu.busy;
  $('#cuSelInvert').disabled = !all || cu.busy;
  const extra = cuSelectable('extra').length;
  $('#cuSelExtra').textContent = `Select all extra copies (${extra.toLocaleString()})`;
  $('#cuSelExtra').disabled = !extra || cu.busy;
}

/** Duplicates: ids "Select all" may pick ('all' = everything but best copies and kept photos;
 *  'extra' = only true copies, not similar shots, which are different moments). */
function cuSelectable(which) {
  const out = [];
  cu.view.duplicates.forEach(g => g.members.forEach(m => {
    if (m.best || m.cleanup_keep) return;
    if (which === 'extra' && m.relation === 'similar') return;
    out.push(m.id);
  }));
  return out;
}

function cuToggle(id, on) {
  const s = cu.sel[cu.tab];
  if (on) s.add(id); else s.delete(id);
  document.querySelectorAll('#cuBody .cu-card[data-id="' + id + '"]').forEach(card => {
    card.classList.toggle('selected', on);
    const cb = card.querySelector('input[type=checkbox]');
    if (cb) cb.checked = on;
  });
  cuDisarm();
  cuUpdateSelBar();
}

function cuSelectIds(ids) {
  const s = cu.sel[cu.tab];
  s.clear();
  ids.forEach(id => s.add(id));
  cuDisarm();
  cuRender();
}

function cuSwitchTab(kind, focus) {
  cu.tab = kind;
  $$('#cleanupDlg [data-cu-tab]').forEach(b => {
    const on = b.dataset.cuTab === kind;
    b.setAttribute('aria-selected', on ? 'true' : 'false');
    b.tabIndex = on ? 0 : -1;
    if (on && focus) b.focus();
  });
  $('#cuCtlBlurry').hidden = kind !== 'blurry';
  $('#cuCtlExposure').hidden = kind !== 'exposure';
  $('#cuCtlDuplicates').hidden = kind !== 'duplicates';
  $('#cuCtlSmall').hidden = kind !== 'small';
  $('#cuCtlOriginals').hidden = kind !== 'originals';
  if (kind === 'originals') cuRestoreCount();
  $('#cuSelExtra').hidden = kind !== 'duplicates';
  cuDisarm();
  cuRender();
  $('#cuBody').scrollTop = 0;
}

// Two clicks instead of a confirm() dialog: the first arms the button and says what will happen.
function cuDisarm() {
  const b = $('#cuDeleteBtn');
  if (cu.armTimer) { clearTimeout(cu.armTimer); cu.armTimer = null; }
  b.classList.remove('armed');
  b.textContent = 'Move selected to Recycle Bin';
  $('#cuDeleteCancel').hidden = true;
}
function cuArm() {
  const ids = [...cu.sel[cu.tab]];
  const b = $('#cuDeleteBtn');
  let text = `Click again to move ${cuPlural(ids.length, 'photo')} to the Recycle Bin`;
  if (cu.tab === 'duplicates') {
    const sel = cu.sel.duplicates;
    const whole = cu.view.duplicates.filter(g => g.members.every(m => sel.has(m.id))).length;
    if (whole) text += ` (this removes every copy of ${cuPlural(whole, 'photo')})`;
  }
  b.textContent = text;
  b.classList.add('armed');
  $('#cuDeleteCancel').hidden = false;
  cu.armTimer = setTimeout(cuDisarm, 10000);
}

function cuShowResult(deleted, failed) {
  const box = $('#cuResult');
  box.innerHTML = '';
  box.classList.toggle('has-fail', failed.length > 0);
  const close = document.createElement('button');
  close.type = 'button';
  close.className = 'close';
  close.textContent = 'Dismiss';
  close.addEventListener('click', () => { box.hidden = true; });
  const line = document.createElement('div');
  line.textContent = `Moved ${cuPlural(deleted, 'photo')} to the Recycle Bin. You can restore ${deleted === 1 ? 'it' : 'them'} from there.`
    + (failed.length ? ` ${failed.length} could not be moved:` : '');
  box.append(close, line);
  if (failed.length) {
    const ul = document.createElement('ul');
    failed.forEach(f => {
      const li = document.createElement('li');
      li.textContent = (cuBase(f.path) || f.id) + ': ' + f.error;
      li.title = f.path || '';
      ul.appendChild(li);
    });
    box.appendChild(ul);
  }
  box.hidden = false;
}

async function cuDelete() {
  const ids = [...cu.sel[cu.tab]];
  if (!ids.length) return;
  cuDisarm();
  cu.busy = true;
  cuUpdateSelBar();
  const gone = new Set();
  const failed = [];
  let stats = null;
  try {
    for (let i = 0; i < ids.length; i += 100) {
      $('#cuSelCount').textContent = `Moving ${Math.min(i + 100, ids.length)} of ${ids.length}…`;
      const r = await api('delete_files', { body: { ids: ids.slice(i, i + 100) } });
      (r.deleted_ids || []).forEach(id => gone.add(id));
      (r.failed || []).forEach(f => failed.push(f));
      stats = r.stats || stats;
    }
  } catch (e) { toast(e.message, 'err', 6000); }
  cu.busy = false;
  if (stats) setStats(stats);
  // Forget the recycled photos everywhere: these lists, every tab's selection, the main grid.
  CU_TABS.forEach(k => gone.forEach(id => cu.sel[k].delete(id)));
  cu.lists.blurry = cu.lists.blurry.filter(r => !gone.has(r.id));
  cu.lists.exposure = cu.lists.exposure.filter(r => !gone.has(r.id));
  cu.lists.small = cu.lists.small.filter(r => !gone.has(r.id));
  cu.lists.originals = cu.lists.originals.filter(r => !gone.has(r.id));
  lastResults = lastResults.filter(r => !gone.has(r.id));
  gone.forEach(id => selectedIds.delete(id));
  renderResults(lastResults);
  cuShowResult(gone.size, failed);
  toast(`Moved ${cuPlural(gone.size, 'photo')} to the Recycle Bin` + (failed.length ? ` (${failed.length} failed)` : ''), failed.length ? 'err' : 'ok');
  try { await cuLoad('duplicates'); } catch (e) { toast(e.message, 'err'); }
  cuFilter('blurry'); cuFilter('exposure'); cuFilter('small'); cuFilter('originals');
  cuRender();
}

async function cuKeep() {
  const ids = [...cu.sel[cu.tab]];
  if (!ids.length) return;
  cu.busy = true;
  cuUpdateSelBar();
  try {
    const r = await api('cleanup_keep', { body: { ids, keep: true } });
    const kept = new Set(ids);
    CU_TABS.forEach(k => kept.forEach(id => cu.sel[k].delete(id)));
    cu.lists.blurry = cu.lists.blurry.filter(x => !kept.has(x.id));
    cu.lists.exposure = cu.lists.exposure.filter(x => !kept.has(x.id));
    cu.lists.small = cu.lists.small.filter(x => !kept.has(x.id));
    cu.lists.originals = cu.lists.originals.filter(x => !kept.has(x.id));
    if (r.status) cuSetStatus(r.status);
    toast(`Keeping ${cuPlural(ids.length, 'photo')}: ${ids.length === 1 ? 'it' : 'they'} won't be suggested again.`);
    await cuLoad('duplicates');
  } catch (e) { toast(e.message, 'err'); }
  cu.busy = false;
  cuFilter('blurry'); cuFilter('exposure'); cuFilter('small'); cuFilter('originals');
  cuRender();
}

// A photo replaced by Fix blur or Enlarge has new pixels: Clean up measures it again (and lists
// it again if it still qualifies) the next time it opens.
function cuReplaced(row) {
  ['blurry', 'exposure', 'small'].forEach(k => {
    cu.lists[k] = cu.lists[k].filter(r => r.id !== row.id);
    cu.sel[k].delete(row.id);
    cuFilter(k);
  });
  if ($('#cleanupDlg').open) cuRender();
}

// The lightbox shows the clicked page's photos; its own Delete is hidden while it does, so
// everything that deletes from here goes through the review screen's selection.
function cuOpenLightbox(items, idx) {
  if (!cu.lbSaved) cu.lbSaved = lastResults;
  lastResults = items;
  $('#lightbox').classList.add('from-cleanup');
  openLightbox(idx);
}
$('#lightbox').addEventListener('close', () => {
  if (!cu.lbSaved) return;
  lastResults = cu.lbSaved;
  cu.lbSaved = null;
  $('#lightbox').classList.remove('from-cleanup');
});
window.addEventListener('keydown', e => {
  if (cu.lbSaved && $('#lightbox').open && e.key === 'Delete') { e.preventDefault(); e.stopPropagation(); }
}, true);

// ---- Fix blur and Enlarge (lib/Deblur.php) ----
// One photo at a time. The work runs in the background on the server (a job keeps going when this
// window is closed); the window polls deblur_status while something is running. The window has two
// uses (db.op): Fix blur (on this PC; cloud AI; and both, the cloud AI finishing the on-PC result)
// and Enlarge (on this PC; cloud AI). Two views: side by side (the original and every result; zoom
// and pan together) and a slider (the original and the picked result on top of each other).
// Save / Replace act on the picked result ("Use this").
const DB_KIND = {
  local:    { op: 'deblur',  label: 'On this PC',                     who: 'the result from this PC' },
  cloud:    { op: 'deblur',  label: 'Cloud AI (redrawn)',             who: 'the cloud AI result', cloud: true },
  chain:    { op: 'deblur',  label: 'On this PC, then cloud AI',      who: 'the two-step result', cloud: true },
  up_local: { op: 'enlarge', label: 'Enlarged on this PC',            who: 'the enlargement from this PC' },
  up_cloud: { op: 'enlarge', label: 'Enlarged by cloud AI (redrawn)', who: 'the cloud AI enlargement', cloud: true },
  color:    { op: '',        label: 'Colour corrected',               who: 'the colour-corrected version' },   // from a batch
  up_local_2x: { op: '',     label: 'Enlarged 2×',                    who: 'the 2× enlargement' },             // from a batch
  fixed:    { op: '',        label: 'All fixes',                      who: 'the all-fixes version' },          // from a batch
  fixed_2x: { op: '',        label: 'All fixes, 2×',                  who: 'the all-fixes version at 2×' },    // from a batch
  seedvr:   { op: '',        label: 'SeedVR2 (fal.ai)',               who: 'the SeedVR2 version', cloud: true },        // from a Quick batch
  topaz:    { op: '',        label: 'Topaz Recover (fal.ai)',         who: 'the Topaz Recover version', cloud: true },  // from a Quick batch
};
const DB_OP = {
  deblur: { title: 'Fix blur', local: 'local', cloud: 'cloud', chain: 'chain', verb: 'Fixing',
    hint: 'On this PC suits camera shake and motion blur. Cloud AI (Google Gemini) can also help out-of-focus photos, but it redraws the picture, so check faces and text. "Cloud AI on the on-PC result" lets the cloud AI finish what this PC started. Every version is saved next to the original as it finishes; "Replace the original" puts the one you pick in its place and keeps the original next to it as "name (original).jpg".' },
  // Compare: every version the photo has (a batch's, or made one at a time), nothing to start.
  review: { title: 'Compare', local: '', cloud: '', chain: '', verb: '',
    hint: 'Every version of this photo, each saved as a copy in the Originals folder inside the photo\'s folder. Zoom in (2×, 4×) to compare. Pick the best ("Use this") and click "Replace the original" to put it in the original\'s place; the original is kept in that Originals folder under its own name (Clean up\'s "Versions & originals" list deletes them in bulk).' },
  enlarge: { title: 'Enlarge', local: 'up_local', cloud: 'up_cloud', chain: '', verb: 'Enlarging',
    hint: 'On this PC sharpens edges as it enlarges and adds nothing that was not there; busy textures can look a little smooth. Cloud AI (Google Gemini) redraws the photo at 2K with more fine detail, so check faces and text. Zoom in (2×, 4×) to compare. Every version is saved next to the original as it finishes; "Replace the original" puts the one you pick in its place and keeps the original next to it as "name (original).jpg".' },
};
const DB_ENLARGE_MAX = <?= (int)Deblur::ENLARGE_MAX_SIDE ?>;   // Deblur::enlargeInfo() decides; this only hides the viewer's button
const db = { op: 'deblur', row: null, show: '', showing: '', timer: null, s: null, wantLocal: false, armed: '', pending: new Set(),
             shown: '', replaceArmed: false, finished: '', view: 'grid', zoom: 1 };
// The kinds a window shows: its own, plus a batch's colour and all-fixes versions when there are
// any; Compare shows every kind that has a version.
const dbKinds = () => Object.keys(DB_KIND).filter(k => {
  const has = !!(db.s && db.s[k] && db.s[k].state !== 'none');
  return db.op === 'review' ? has : DB_KIND[k].op === db.op || (DB_KIND[k].op === '' && has);
});
const dbPane = k => document.querySelector('#dbGrid .db-pane[data-kind="' + k + '"]');

function dbFmtSecs(s) {
  s = Math.max(0, Math.round(s));
  return s < 60 ? s + ' s' : Math.floor(s / 60) + ' min' + (s % 60 >= 30 ? ' 30 s' : '');
}
function dbStatus(text, err = false, done = false) {
  const el = $('#dbStatus');
  el.textContent = text;
  el.classList.toggle('err', err);
  el.classList.toggle('done', done);
}
function dbResultUrl(kind, stamp) {
  return 'api.php?action=deblur_image&id=' + encodeURIComponent(db.row.id) + '&kind=' + kind + '&t=' + encodeURIComponent(stamp);
}
// Each pane's caption gives the picture's size as shown (the browser applies EXIF orientation).
function dbCaption(img, label) {
  const cap = img.closest('figure').querySelector('.db-cap');
  cap.textContent = label;
  img.onload = () => { cap.textContent = label + ' · ' + img.naturalWidth + '×' + img.naturalHeight; };
}
function dbSetOrig(row) {
  const orig = 'file.php?id=' + encodeURIComponent(row.id) + (row.v ? '&v=' + row.v : '');
  $('#dbBefore').src = orig;
  const img = $('#dbPaneOrig img');
  dbCaption(img, 'Original');
  img.src = orig;
}
function dbOpen(row, op = 'deblur') {
  if (!row || !row.id || !DB_OP[op]) return;
  const o = DB_OP[op];
  clearTimeout(db.replaceTimer);
  Object.assign(db, { op, row, solo: '', show: o.local, showing: '', s: null, wantLocal: false, armed: '', replaceArmed: false, replaceMsg: '', finished: '', shown: '', pending: new Set(), aiShown: false });
  $('#dbTitle').textContent = o.title;
  $('#dbClose').setAttribute('aria-label', 'Close ' + o.title);
  $('#dbHint').textContent = o.hint;
  $('#dbChainBtn').hidden = !o.chain;
  $('#dbLocalBtn').hidden = !o.local;
  $('#dbCloudBtn').hidden = !o.cloud;
  $('#dbName').textContent = cuBase(row.path);
  $('#dbName').title = row.path || '';
  dbSetOrig(row);
  Object.keys(DB_KIND).forEach(k => {
    const p = dbPane(k), img = p.querySelector('img');
    img.hidden = true; img.removeAttribute('src'); img.dataset.src = ''; p.hidden = true;
    p.querySelector('.db-pane-note').textContent = '';
  });
  $('#dbPaneKept').hidden = true;
  $('#dbPaneKept img').removeAttribute('src');
  $('#dbPaneKept img').dataset.src = '';
  dbSetAfter(null);
  $('#dbSlider').value = 50;
  dbSlide();
  dbSetZoom(1);
  dbSetView(db.view);
  dbStatus('');
  ['#dbLocalBtn', '#dbCloudBtn', '#dbChainBtn', '#dbSaveBtn', '#dbReplaceBtn'].forEach(b => { $(b).disabled = true; });
  $('#dbSaveBtn').hidden = true;
  $('#deblurDlg').showModal();
  dbRefresh(true);
}

// ---- views ----
function dbSetView(v) {
  db.view = v;
  $('#dbGrid').hidden = v !== 'grid';
  $('#dbCompare').hidden = v !== 'slider';
  $('#dbZoomBar').hidden = v !== 'grid';
  $('#dbViewGrid').setAttribute('aria-pressed', v === 'grid' ? 'true' : 'false');
  $('#dbViewSlider').setAttribute('aria-pressed', v === 'slider' ? 'true' : 'false');
  if (v !== 'grid') { db.solo = ''; dbApplySolo(); }
  dbLayout();
}
$('#dbViewGrid').addEventListener('click', () => { dbSetView('grid'); dbRefresh(); });
$('#dbViewSlider').addEventListener('click', () => { dbSetView('slider'); dbRefresh(); });

// Side by side: all panes zoom together; moving the mouse over any pane moves the same spot into
// view in all of them, so one detail can be compared across the original and every result.
function dbSetZoom(z) {
  db.zoom = z;
  $$('#dbZoomBar button').forEach(b => b.setAttribute('aria-pressed', +b.dataset.zoom === z ? 'true' : 'false'));
  $$('#dbGrid .db-pane img').forEach(img => {
    img.style.transform = z > 1 ? `scale(${z})` : '';
    if (z === 1) img.style.transformOrigin = '50% 50%';
  });
}
$$('#dbZoomBar button').forEach(b => b.addEventListener('click', () => dbSetZoom(+b.dataset.zoom)));
$('#dbGrid').addEventListener('pointermove', e => {
  if (db.zoom === 1) return;
  const pane = e.target.closest('.db-pane');
  if (!pane) return;
  const r = pane.getBoundingClientRect();
  const x = Math.min(100, Math.max(0, (e.clientX - r.left) / r.width * 100));
  const y = Math.min(100, Math.max(0, (e.clientY - r.top) / r.height * 100));
  $$('#dbGrid .db-pane img').forEach(img => { img.style.transformOrigin = `${x}% ${y}%`; });
});
function dbPick(kind) {
  db.show = kind;
  db.replaceArmed = false;
  db.finished = '';
  dbRefresh();
}
$$('#dbGrid .db-pick').forEach(b => b.addEventListener('click', () => dbPick(b.dataset.kind)));
$$('#dbGrid .db-pane').forEach(p => {
  const img = p.querySelector('img'), box = document.createElement('div');
  box.className = 'db-imgbox';
  img.replaceWith(box);
  box.appendChild(img);
  p.insertBefore(p.querySelector('figcaption'), box);
});
$('#dbGrid').addEventListener('click', e => {
  const box = e.target.closest('.db-imgbox');
  if (!box || box.querySelector('img').hidden) return;
  dbSolo(db.solo ? '' : dbKey(box.closest('.db-pane')));
});
$('#dbFlipPrev').addEventListener('click', () => dbFlip(-1));
$('#dbFlipNext').addEventListener('click', () => dbFlip(1));
$('#dbFlipAll').addEventListener('click', () => dbSolo(''));
$('#dbPaneOrig img').addEventListener('load', dbLayout);
window.addEventListener('resize', () => { if ($('#deblurDlg').open) dbLayout(); });
$('#deblurDlg').addEventListener('keydown', e => {
  if (!db.solo || e.target.closest('input, textarea, select')) return;
  if (e.key === 'ArrowRight') { e.preventDefault(); dbFlip(1); }
  else if (e.key === 'ArrowLeft') { e.preventDefault(); dbFlip(-1); }
  else if (e.key === 'Escape') { e.preventDefault(); dbSolo(''); }
});
$('#deblurDlg').addEventListener('cancel', e => { if (db.solo) { e.preventDefault(); dbSolo(''); } });

// Slider view.
function dbSetAfter(kind, stamp = '') {
  const img = $('#dbAfter');
  const on = !!kind;
  ['#dbAfter', '#dbLine', '#dbTagR', '#dbSlider'].forEach(s => { $(s).hidden = !on; });
  if (!on) { img.removeAttribute('src'); db.shown = ''; return; }
  const key = kind + '|' + stamp;
  if (db.shown === key) return;
  db.shown = key;
  $('#dbTagR').textContent = DB_KIND[kind].label;
  img.src = dbResultUrl(kind, stamp);
}
function dbSlide() {
  const v = +$('#dbSlider').value;
  $('#dbAfter').style.clipPath = `inset(0 0 0 ${v}%)`;
  $('#dbLine').style.left = v + '%';
}
$('#dbSlider').addEventListener('input', dbSlide);

// Which result the slider shows, when there is more than one.
function dbRenderWhich(done) {
  const box = $('#dbWhich');
  box.hidden = db.view !== 'slider' || done.length < 2;
  if (box.hidden) return;
  const key = done.join(',');
  if (box.dataset.kinds !== key) {
    box.dataset.kinds = key;
    box.textContent = '';
    done.forEach(k => {
      const b = document.createElement('button');
      b.type = 'button';
      b.dataset.kind = k;
      b.textContent = DB_KIND[k].label;
      b.addEventListener('click', () => dbPick(k));
      box.appendChild(b);
    });
  }
  box.querySelectorAll('button').forEach(b => b.setAttribute('aria-pressed', b.dataset.kind === db.showing ? 'true' : 'false'));
}

function dbRunningNote(k, j) {
  if (DB_KIND[k].cloud) return 'Google Gemini is working: usually 10–40 seconds…';
  const verb = DB_OP[db.op].verb;
  return j.total ? `${verb} on this PC: part ${j.done} of ${j.total}` + (j.done ? `, about ${dbFmtSecs(j.eta || 0)} left` : '') : 'Starting…';
}

// A batch's AI pick (Deblur::aiPick), shown on the captions.
function dbAiMark(s, k) {
  const a = s && s.ai_pick;
  if (!a) return '';
  return (a.kind === k ? ' · ★ AI pick' : '') + ((a.distorted || []).includes(k) ? ' · ⚠ faces distorted (AI)' : '');
}
// Panes in a logical order: each fix, then the sizes, then the combined ones, then the cloud ones.
const DB_PANE_ORDER = ['local', 'color', 'up_local_2x', 'up_local', 'fixed_2x', 'fixed', 'cloud', 'seedvr', 'topaz', 'chain', 'up_cloud'];
function dbRenderPanes(s) {
  const kinds = dbKinds();
  const shown = kinds.filter(k => s[k].state !== 'none');
  const n = 1 + shown.length;
  // Up to three side by side; four as two rows of two, so each stays big enough to judge.

  for (const k of kinds) {
    const j = s[k], pane = dbPane(k);
    const img = pane.querySelector('img'), note = pane.querySelector('.db-pane-note'), pick = pane.querySelector('.db-pick');
    pane.hidden = j.state === 'none';
    pane.style.order = String(DB_PANE_ORDER.indexOf(k) + 1);   // the original (order 0) first, then the logical order
    if (j.state === 'done') {
      const src = dbResultUrl(k, String(j.updated || ''));
      if (img.dataset.src !== src) { dbCaption(img, (j.label || DB_KIND[k].label) + dbAiMark(s, k)); img.src = src; img.dataset.src = src; }
      img.hidden = false;
      note.textContent = j.saved ? '✓ Saved as “' + j.saved + '”' : j.save_error ? 'Not saved: ' + j.save_error : j.autosave ? 'Saving a copy…' : '';
    } else {
      img.hidden = true;
      img.removeAttribute('src');
      img.dataset.src = '';
      pane.querySelector('.db-cap').textContent = DB_KIND[k].label;
      note.textContent = j.state === 'running' ? dbRunningNote(k, j) : j.state === 'error' ? DB_KIND[k].label + ': ' + j.error : '';
    }
    pick.disabled = j.state !== 'done';
    pick.setAttribute('aria-pressed', db.showing === k ? 'true' : 'false');
    pick.textContent = db.showing === k ? 'Using this ✓' : 'Use this';
    pane.classList.toggle('picked', db.showing === k);
  }
  // A photo a fix replaced: its kept original beside it, and the photo itself is "Now".
  const kp = $('#dbPaneKept'), kimg = kp.querySelector('img');
  if (s.kept_original_id) {
    const src = 'file.php?id=' + encodeURIComponent(s.kept_original_id);
    if (kimg.dataset.src !== src) { dbCaption(kimg, 'Original (kept)'); kimg.src = src; kimg.dataset.src = src; }
    kp.hidden = false;
    kp.style.order = '-1';
    const fx = fixList(s);
    const oi = $('#dbPaneOrig img'), cap = $('#dbPaneOrig .db-cap'), lab = fx.length ? 'Now: ' + fixesLine(fx) : 'Now (replaced by a fix)';
    cap.title = fx.map(fixFull).join('\n');
    if (!cap.textContent.startsWith(lab)) {
      dbCaption(oi, lab);
      if (oi.complete && oi.naturalWidth) cap.textContent = lab + ' · ' + oi.naturalWidth + '×' + oi.naturalHeight;
    }
  } else if (!kp.hidden) {
    kp.hidden = true;
    kimg.removeAttribute('src');
    kimg.dataset.src = '';
  }
  dbApplySolo();
  dbLayout();
}

// As many columns as make each picture largest, for this photo's shape and this window: a
// portrait photo gets more columns, a landscape one more rows.
function dbLayout() {
  const g = $('#dbGrid');
  if (g.hidden) return;
  const n = Math.max(1, [...g.querySelectorAll('.db-pane')].filter(p => !p.hidden && !p.classList.contains('db-off')).length);
  const W = g.clientWidth - 12, H = g.clientHeight - 12;
  const o = $('#dbPaneOrig img');
  const a = o.naturalWidth && o.naturalHeight ? o.naturalWidth / o.naturalHeight
    : db.row && db.row.width && db.row.height ? db.row.width / db.row.height : 4 / 3;
  let best = 1, bestArea = -1;
  for (let c = 1; c <= n; c++) {
    const r = Math.ceil(n / c);
    const cw = (W - (c - 1) * 6) / c, ch = (H - (r - 1) * 6) / r - 44;   // the strips above and below
    if (cw <= 0 || ch <= 0) continue;
    const w = Math.min(cw, ch * a), area = w * w / a;
    if (area > bestArea + 1) { bestArea = area; best = c; }
  }
  g.style.gridTemplateColumns = `repeat(${best}, minmax(0, 1fr))`;
  g.style.gridTemplateRows = `repeat(${Math.ceil(n / best)}, minmax(0, 1fr))`;
}
// One version at a time, full size ("solo"): click a picture, then ← → flip through the original
// and every version in the same place, the quickest way to see what changed. Esc or a click goes
// back to all of them.
const dbKey = p => p.dataset.kind || 'orig';
function dbFlipPanes() {
  return [...$$('#dbGrid .db-pane')].filter(p => !p.hidden && !p.querySelector('img').hidden)
    .sort((a, b) => (+a.style.order || 0) - (+b.style.order || 0));
}
function dbApplySolo() {
  const panes = dbFlipPanes();
  if (db.solo && !panes.some(p => dbKey(p) === db.solo)) db.solo = '';
  $$('#dbGrid .db-pane').forEach(p => p.classList.toggle('db-off', !!db.solo && dbKey(p) !== db.solo));
  $('#dbGrid').classList.toggle('solo', !!db.solo);
  $('#dbFlipBar').hidden = !db.solo;
  if (db.solo) $('#dbFlipName').textContent = `${panes.findIndex(p => dbKey(p) === db.solo) + 1} of ${panes.length}`;
}
function dbSolo(k) { db.solo = k; dbApplySolo(); dbLayout(); }
function dbFlip(d) {
  const panes = dbFlipPanes();
  if (!db.solo || !panes.length) return;
  const i = panes.findIndex(p => dbKey(p) === db.solo);
  dbSolo(dbKey(panes[(i + d + panes.length) % panes.length]));
}

async function dbRefresh(auto = false) {
  clearTimeout(db.timer);
  if (!$('#deblurDlg').open || !db.row) return;
  let s;
  try { s = await api('deblur_status', { qs: 'id=' + encodeURIComponent(db.row.id) }); }
  catch (e) { dbStatus(e.message, true); return; }
  db.s = s;
  const o = DB_OP[db.op], kinds = dbKinds(), st = s.setup;
  const none = { state: 'none' };
  const L = (o.local && s[o.local]) || none, C = (o.cloud && s[o.cloud]) || none, X = o.chain ? s[o.chain] : null;
  const ready = db.op === 'review' || (db.op === 'enlarge' ? s.up_ready : s.ready);
  const en = s.enlarge || { ok: true, cloud_ok: true, scale: 4 };
  const localOk = db.op !== 'enlarge' || en.ok;
  const cloudOk = db.op !== 'enlarge' || en.cloud_ok;
  const settingUp = !!(st && !st.done && !st.error);
  const setupMine = st && (st.which || 'deblur') === (db.op === 'enlarge' ? 'enlarge' : 'deblur');
  const running = kinds.filter(k => s[k].state === 'running');
  // A finished job saves its copy a moment later (the page keeps asking until it has).
  const saving = kinds.filter(k => s[k].state === 'done' && s[k].autosave && !s[k].saved && !s[k].save_error);
  const busy = settingUp || running.length > 0 || saving.length > 0;
  for (const k of kinds) {   // say so as each version is saved, and put it in the grid
    const j = s[k];   // (by kind: a job's start time changes once it reports its own)
    if (j.state === 'running' || saving.includes(k)) db.pending.add(k);
    else if (db.pending.delete(k) && j.saved) dbAnnounceSaved(db.row.id, j);
  }

  // Start on this PC straight away when it is set up and nothing has been tried yet (or when a
  // setup the user started from here has just finished).
  // Only when this photo has no results at all here (not when there is a batch result to compare).
  if (o.local && ready && localOk && L.state === 'none' && !running.length && (db.wantLocal || (auto && kinds.every(k => s[k].state === 'none')))) {
    db.wantLocal = false;
    return dbStart(o.local);
  }

  // The picked result (db.show stays picked while it is still being made), else the newest done.
  const done = kinds.filter(k => s[k].state === 'done');
  if (!db.aiShown && s.ai_pick) {   // once: open on the version the AI picked
    db.aiShown = true;
    if (done.includes(s.ai_pick.kind)) db.show = s.ai_pick.kind;
  }
  db.showing = done.includes(db.show) ? db.show : (done[done.length - 1] || '');
  dbRenderPanes(s);
  if (db.showing) dbSetAfter(db.showing, String(s[db.showing].updated || ''));
  else dbSetAfter(null);
  dbRenderWhich(done);

  // Status line and progress bar.
  const prog = $('#dbProg');
  prog.hidden = true;
  const picked = db.showing ? s[db.showing] : null;
  const errs = kinds.filter(k => s[k].state === 'error');
  const what = (st && st.which === 'enlarge') || (!st && db.op === 'enlarge') ? 'Enlarge' : 'Fix blur';
  if (db.replaceArmed && db.replaceMsg) {
    dbStatus(db.replaceMsg);   // while the red confirm button waits for its second click
  } else if (db.finished && !busy) {
    dbStatus(db.finished, false, true);   // "Replaced …" stays until something new starts
  } else if (settingUp) {
    const pct = st.total ? Math.floor(100 * st.got / st.total) : 0;
    dbStatus(st.status === 'installing' ? `Setting up ${what}: installing…`
      : `Setting up ${what} (one-time download of about ${Math.max(1, Math.round(st.total / 1048576))} MB): ${st.file || ''} ${pct}%`);
    prog.hidden = false; prog.value = pct;
  } else if (running.length && db.view === 'slider') {
    const k = running[0], j = s[k];
    if (DB_KIND[k].cloud) {
      dbStatus('Sending the photo to Google Gemini: usually 10–40 seconds…');
    } else {
      const pct = j.total ? Math.floor(100 * j.done / j.total) : 0;
      dbStatus(dbRunningNote(k, j) + (j.total ? '. You can close this window; it carries on.' : ''));
      prog.hidden = false; prog.value = pct;
    }
  } else if (!ready && setupMine && st.error) {
    dbStatus(`Setting up ${what} failed: ` + st.error, true);
  } else if (!localOk && !picked) {
    dbStatus(`This photo is already ${en.width}×${en.height}: Enlarge is for photos up to ${Number(en.max_side).toLocaleString()} px on the long side.`);
  } else if (picked && picked.saved && s.ai_pick && (s.ai_pick.kind === db.showing || s.ai_pick.kind === 'original')) {
    dbStatus((s.ai_pick.kind === 'original' ? 'AI pick: keep the original. ' : `AI pick: ${(picked.label || DB_KIND[db.showing].label).replace(/^Batch: /, '')}. `)
      + (s.ai_pick.reason || '') + ' Every version is saved next to the original; to put one in the original\'s place, pick it ("Use this") and click "Replace the original".');
  } else if (picked && picked.saved) {
    dbStatus('✓ ' + (done.length > 1 ? 'Every version is saved next to the original; this one as “' + picked.saved + '”.' : 'Saved as “' + picked.saved + '” next to the original.')
      + ' To put a version in the original\'s place, pick it ("Use this") and click "Replace the original".', false, true);
  } else if (picked) {
    const k = db.showing, dims = picked.width && picked.height ? `${picked.width}×${picked.height}, ` : '';
    dbStatus((k === 'chain'
      ? `Using the two-step result (fixed on this PC, then redrawn by Google Gemini in ${dbFmtSecs(picked.seconds || 0)}): check faces and text.`
      : DB_KIND[k].cloud
        ? `Using ${DB_KIND[k].who} (${dims}redrawn by Google Gemini in ${dbFmtSecs(picked.seconds || 0)}): check faces and text.`
        : `Using ${DB_KIND[k].who} (${dims}made in ${dbFmtSecs(picked.seconds || 0)}).`)
      + (picked.save_error ? ' It could not be saved automatically (' + picked.save_error + '): click "Save as a copy" to try again.'
        : picked.autosave ? ' Saving a copy next to the original…' : ' Click "Save as a copy" to keep it.'), !!picked.save_error);
  } else if (busy) {
    dbStatus('Working… the results appear above as they finish. You can close this window; it carries on.');
  } else if (errs.length) {
    dbStatus(DB_KIND[errs[0]].label + ': ' + s[errs[0]].error, true);
  } else if (!ready) {
    dbStatus(db.op === 'enlarge'
      ? `Enlarging on this PC needs a one-time download of about ${s.up_download_mb} MB (the AI model${s.ready ? '' : ' and the program that runs it'}). Photos never leave this PC.`
      : `Fixing on this PC needs a one-time download of about ${s.download_mb} MB (the AI model and the program that runs it). Photos never leave this PC.`);
  } else {
    dbStatus('');
  }

  // Buttons.
  const lb = $('#dbLocalBtn'), cb = $('#dbCloudBtn'), xb = $('#dbChainBtn');
  lb.disabled = busy || !localOk;
  if (db.op === 'enlarge') {
    lb.textContent = !ready ? (settingUp ? 'Setting up…' : `Set up enlarging (${s.up_download_mb} MB)`)
      : L.state === 'running' ? 'Enlarging…' : (L.state === 'done' || L.state === 'error') ? 'Enlarge again on this PC' : `Enlarge ${en.scale}× on this PC`;
  } else {
    lb.textContent = !ready ? (settingUp ? 'Setting up…' : `Set up on this PC (${s.download_mb} MB)`)
      : L.state === 'running' ? 'Fixing…' : (L.state === 'done' || L.state === 'error') ? 'Fix again on this PC' : 'Fix on this PC';
  }
  const cost = db.op === 'enlarge' ? s.up_cloud_cost : s.cloud_cost;
  cb.disabled = C.state === 'running' || !cloudOk;
  cb.title = !cloudOk ? 'The cloud AI draws at 2K (2048 px): this photo is already that large.'
    : s.cloud_4k && db.op !== 'enlarge' ? 'This photo is over 2K, so the cloud AI draws it at 4K (it would come back smaller at 2K).' : '';
  cb.dataset.kind = o.cloud;
  cb.dataset.label = C.state === 'running' ? 'Cloud AI working…'
    : `${db.op === 'enlarge' ? 'Enlarge with cloud AI' : 'Try cloud AI'}${C.state === 'done' ? ' again' : ''} (${cost})`;
  cb.textContent = db.armed === o.cloud && C.state !== 'running' ? 'Send to Google' : cb.dataset.label;
  if (X) {
    xb.disabled = X.state === 'running' || L.state !== 'done';
    xb.title = L.state === 'done' ? 'Send the result from this PC to Google Gemini to finish' : 'Fix it on this PC first';
    xb.dataset.kind = o.chain;
    xb.dataset.label = X.state === 'running' ? 'Cloud AI working…'
      : X.state === 'done' ? 'Cloud AI on the on-PC result again' : `Cloud AI on the on-PC result (${s.cloud_cost})`;
    xb.textContent = db.armed === o.chain && X.state !== 'running' ? 'Send to Google' : xb.dataset.label;
  }
  const sv = $('#dbSaveBtn');   // only for a result its job did not (or could not) save
  sv.hidden = !picked || !!picked.saved || (!!picked.autosave && !picked.save_error) || !!db.finished;
  sv.disabled = false;
  const rb = $('#dbReplaceBtn');
  rb.disabled = !picked || !!db.finished;
  rb.textContent = db.finished ? 'Replaced ✓' : db.replaceArmed ? 'Confirm: replace the original' : 'Replace the original';
  rb.classList.toggle('confirm-armed', db.replaceArmed && !db.finished);
  $('#dbRestoreBtn').hidden = !s.kept_original;

  if (busy) db.timer = setTimeout(() => dbRefresh(), 1500);
}

async function dbAnnounceSaved(origId, j) {
  toast('Saved “' + j.saved + '” next to the original.');
  if (!j.saved_id) return;
  try {
    setStats(await api('stats'));   // (versions are not shown in the gallery: Compare and Clean up show them)
  } catch (e) { }
}

async function dbStart(kind) {
  db.finished = '';
  db.replaceArmed = false;
  db.armed = '';
  const btn = DB_KIND[kind].cloud ? (kind === 'chain' ? $('#dbChainBtn') : $('#dbCloudBtn')) : $('#dbLocalBtn');
  btn.disabled = true;
  btn.textContent = 'Starting…';   // starting the background job takes a second
  try {
    await api('deblur_start', { body: { id: db.row.id, kind } });
    db.show = kind;
  } catch (e) { dbStatus(e.message, true); }
  dbRefresh();
}

$('#dbLocalBtn').addEventListener('click', async () => {
  const s = db.s;
  if (!s) return;
  const enlarge = db.op === 'enlarge';
  if (!(enlarge ? s.up_ready : s.ready)) {
    db.wantLocal = true;
    try { await api('deblur_setup', { body: { which: enlarge ? 'enlarge' : 'deblur' } }); } catch (e) { dbStatus(e.message, true); return; }
    return dbRefresh();
  }
  dbStart(DB_OP[db.op].local);
});
// Cloud AI buttons take two clicks: they send the photo to Google and cost money.
function dbCloudClick(kind) {
  const s = db.s;
  if (!s) return;
  if (!s.cloud_key) {
    dbStatus('Cloud AI needs your Google Gemini API key: add it in Settings > Fix blur.', true);
    return;
  }
  if (db.armed !== kind) {
    db.armed = kind;
    const [cost, model] = kind === 'up_cloud' ? [s.up_cloud_cost, s.up_cloud_model] : [s.cloud_cost, s.cloud_model];
    dbStatus((kind === 'chain' ? 'This sends the result from this PC to Google' : 'This sends the photo to Google')
      + ` and costs ${cost} (${model}). Click "Send to Google" to go ahead.`);
    [$('#dbCloudBtn'), $('#dbChainBtn')].forEach(b => { b.textContent = b.dataset.kind === kind ? 'Send to Google' : b.dataset.label; });
    return;
  }
  dbStart(kind);
}
$('#dbCloudBtn').addEventListener('click', () => dbCloudClick(DB_OP[db.op].cloud));
$('#dbChainBtn').addEventListener('click', () => dbCloudClick('chain'));

$('#dbSaveBtn').addEventListener('click', async () => {
  const id = db.row.id, kind = db.showing;
  if (!kind) return;
  $('#dbSaveBtn').disabled = true;
  try {
    const res = await api('deblur_save', { body: { id, kind } });
    setStats(res.stats);
    toast('Saved “' + res.name + '” next to the original.');
  } catch (e) {
    dbStatus(e.message, true);
  }
  dbRefresh();
});
$('#dbReplaceBtn').addEventListener('click', async () => {
  const id = db.row.id, kind = db.showing, s = db.s;
  if (!kind || !s) return;
  if (!db.replaceArmed) {   // two clicks: the first turns the button red for 8 seconds
    db.replaceArmed = true;
    const j = s[kind] || {}, r = s.enlarge || {};   // the original's own size, read from the file
    const smaller = j.width && r.width && r.height && j.width * j.height < r.width * r.height * 0.9
      ? ` Note: this result (${j.width}×${j.height}) is smaller than the original (${r.width}×${r.height}).` : '';
    db.replaceMsg = 'Click the red button within 8 seconds to replace the original with ' + DB_KIND[kind].who
      + ': this version takes its name, description and place, and the original is kept as “Originals\\' + cuBase(db.row.path) + '”'
      + (j.saved ? ' (its saved copy, “' + j.saved + '”, goes too, so there is no duplicate; the other versions stay).' : '.') + smaller;
    dbStatus(db.replaceMsg);
    const rb = $('#dbReplaceBtn');
    rb.textContent = 'Confirm: replace the original';
    rb.classList.add('confirm-armed');
    clearTimeout(db.replaceTimer);
    db.replaceTimer = setTimeout(() => { db.replaceArmed = false; dbRefresh(); }, 8000);
    return;
  }
  clearTimeout(db.replaceTimer);
  db.replaceArmed = false;
  $('#dbReplaceBtn').disabled = true;
  $('#dbSaveBtn').disabled = true;
  try {
    const res = await api('deblur_save', { body: { id, kind, mode: 'replace' } });
    const row = res.image;
    const i = lastResults.findIndex(x => x.id === id);
    if (i >= 0) {
      lastResults[i] = Object.assign({}, lastResults[i], row);
      if (document.querySelector('.card[data-id="' + id + '"]')) renderResults(lastResults);
      if ($('#lightbox').open && lbIndex === i) lbShowImage(lastResults[i]);
    }
    if (res.removed_copy) {
      lastResults = lastResults.filter(x => x.id !== res.removed_copy);
      if (document.querySelector('.card[data-id="' + id + '"]')) renderResults(lastResults);
    }
    db.row = Object.assign({}, db.row, row);
    dbSetOrig(db.row);
    setStats(res.stats);
    cuReplaced(db.row);
    const keptName = res.kept ? res.kept.path.split('/').pop() : '';
    db.finished = '✓ Replaced “' + res.name + '” with ' + DB_KIND[kind].who + '. The original is kept as “' + keptName + '”' + (res.removed_copy ? '; the other saved versions stay next to it.' : '.');
    toast('Replaced “' + res.name + '”. The original is kept as “' + keptName + '”.');
  } catch (e) {
    dbStatus(e.message, true);
  }
  dbRefresh();
});
$('#dbClose').addEventListener('click', () => $('#deblurDlg').close());
$('#dbRestoreBtn').addEventListener('click', () => {
  const b = $('#dbRestoreBtn');
  armedClick(b, 'Confirm: restore the original', async () => {
    b.disabled = true;
    try {
      const res = await restoreOriginal(db.row.id);
      db.row = Object.assign({}, db.row, res.image);
      dbSetOrig(db.row);
      db.finished = '';
      dbStatus(`✓ Restored the original. The version that had replaced it is kept as “${res.version}”.`, false, true);
    } catch (e) { dbStatus(e.message, true); }
    b.disabled = false;
    dbRefresh();
  });
});
// Keys belong to this window while it is open (not to the photo view or Clean up behind it).
$('#deblurDlg').addEventListener('keydown', e => e.stopPropagation());
$('#deblurDlg').addEventListener('close', () => { clearTimeout(db.timer); });

// ---- Queue (lib/Deblur.php queue()): the batch, every Fix blur / Enlarge job, and describing ----
// The header button shows how many things are in progress (checked every 10 s; every 2 s while
// the Queue is open). Everything listed runs on the server and carries on with the page closed.
const QJ_KIND = { local: 'Fix blur on this PC', cloud: 'Fix blur with cloud AI', chain: 'Fix blur on this PC, then cloud AI',
                  up_local: 'Enlarge on this PC', up_cloud: 'Enlarge with cloud AI',
                  seedvr: 'Fix blur with SeedVR2 (fal.ai)', topaz: 'Fix blur with Topaz Recover (fal.ai)' };
const QB_STEP = { deblur: 'remove blur', color: 'correct colour', enlarge: 'enlarge small photos' };
const qs = { timer: null, stopArmed: false, lastBatch: '', batchId: '' };

function qRow(name, title, what, err, btnText, onClick, onClear) {
  const row = document.createElement('div');
  row.className = 'q-row' + (err ? ' err' : '');
  const a = document.createElement('span');
  a.className = 'q-name';
  a.textContent = name;
  a.title = title || name;
  const b = document.createElement('span');
  b.className = 'q-what';
  b.textContent = what;
  b.title = what;
  row.append(a, b);
  if (btnText) {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.textContent = btnText;
    btn.setAttribute('aria-label', btnText + ': ' + name);
    btn.addEventListener('click', onClick);
    row.appendChild(btn);
  } else {
    row.appendChild(document.createElement('span'));
  }
  // × takes a finished line off the list (Deblur::queueClear); the photo and its versions stay.
  if (onClear) {
    const x = document.createElement('button');
    x.type = 'button';
    x.className = 'q-x';
    x.textContent = '×';
    x.title = 'Remove from the list (the photo and its versions stay)';
    x.setAttribute('aria-label', 'Remove from the list: ' + name);
    x.addEventListener('click', onClear);
    row.appendChild(x);
  } else {
    row.appendChild(document.createElement('span'));
  }
  return row;
}
async function qClear(body) {
  try { await api('queue_clear', { body }); } catch (e) { toast(e.message, 'err'); }
  qTick();
}
const QB_ENGINE = { local: 'This PC', quick: 'Quick', cloud: 'Cloud AI only', chain: 'This PC, then cloud AI' };
const qWhen = t => t ? new Date(t * 1000).toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '';

function qJobText(j) {
  const cloud = j.kind === 'cloud' || j.kind === 'chain' || j.kind === 'up_cloud';
  const what = QJ_KIND[j.kind] || j.kind;
  if (j.state === 'running') {
    return what + ': ' + (cloud ? 'Google Gemini is working…' : j.total ? `part ${j.done} of ${j.total}` + (j.done ? `, about ${dbFmtSecs(j.eta || 0)} left` : '') : 'starting…');
  }
  if (j.saved) return what + ': saved as “' + j.saved + '”';
  if (j.error) return what + ': failed: ' + j.error;
  if (j.active) return what + ': saving a copy…';
  return what + ': done';
}

function qBatchText(b) {
  const items = b.items || [];
  const c = { done: 0, skipped: 0, error: 0, cancelled: 0, queued: 0, running: 0 };
  items.forEach(i => { c[i.state] = (c[i.state] || 0) + 1; });
  const total = items.length, finished = c.done + c.skipped + c.error;
  const steps = (b.steps || []).map(s => QB_STEP[s] || s).join(', ');
  const cur = items.find(i => i.state === 'running');
  let line;
  if (b.state === 'running') {
    // Time left: the average of the photos finished so far, times those still to do.
    const secs = items.filter(i => ['done', 'skipped', 'error'].includes(i.state)).map(i => i.seconds || 0);
    const left = secs.length ? Math.round(secs.reduce((x, y) => x + y, 0) / secs.length * (c.queued + c.running)) : 0;
    line = b.cancelling ? 'Stopping…'
      : `Photo ${Math.min(finished + 1, total)} of ${total} (${steps})` + (cur ? `: ${cur.name}, ${cur.step || 'starting'}`
        + (cur.total ? ` (part ${cur.done} of ${cur.total})` : '') : '') + (left ? `. About ${dbFmtSecs(left)} left for the batch.` : '.');
  } else if (b.state === 'done') {
    line = `Finished (${steps}): ${c.done.toLocaleString()} fixed` + (c.skipped ? `, ${c.skipped} needed no change` : '') + (c.error ? `, ${c.error} failed` : '') + '.';
  } else {
    line = (b.note ? b.note + ' ' : '') + `Stopped (${steps}): ${c.done.toLocaleString()} fixed, ${(c.cancelled + c.queued).toLocaleString()} not done.`;
  }
  return { line, c, total, finished };
}

function qRender(d) {
  qBadge(d.active || 0);
  $('#qSub').textContent = d.active ? `${d.active} in progress` : 'Nothing in progress';
  const b = d.batch;
  const hist = d.history || [];
  const live = !!b && b.state === 'running';
  $('#qBatch').hidden = !live && !hist.length;
  $('#qBatchLive').hidden = !live;
  qs.batchId = b ? b.id : '';
  if (live) {
    const t = qBatchText(b);
    $('#qBatchLine').textContent = t.line;
    $('#qBatchProg').hidden = b.state !== 'running';
    $('#qBatchProg').value = t.total ? Math.round(100 * t.finished / t.total) : 0;
    $('#qBatchCounts').textContent = `${t.c.done.toLocaleString()} fixed · ${t.c.skipped} unchanged · ${t.c.error} failed · ${t.c.queued.toLocaleString()} waiting`
      + (b.already ? ` · ${b.already} left out (already fixed this way)` : '')
      + '. Every version is saved as a copy in the photo\'s Originals folder; "Review the results so far" shows each finished photo with its versions.';
    $('#qReviewBtn').hidden = !t.c.done;
    const stop = $('#qStopBtn');
    stop.hidden = b.state !== 'running' || !!b.cancelling;
    if (stop.hidden) qs.stopArmed = false;
    stop.textContent = qs.stopArmed ? 'Click again to stop' : 'Stop the batch';

    const list = $('#qBatchList');
    list.textContent = '';
    const order = { running: 0, error: 1, done: 2, skipped: 3, cancelled: 4, queued: 5 };
    const shown = (b.items || []).map((it, i) => ({ it, i })).filter(x => x.it.state !== 'queued')
      .sort((x, y) => (order[x.it.state] - order[y.it.state]) || (y.i - x.i)).slice(0, 200);
    shown.forEach(({ it }) => {
      const what = it.state === 'running' ? 'Working: ' + (it.step || 'starting') + (it.total ? ` (part ${it.done} of ${it.total})` : '')
        : it.state === 'done' ? (it.note || 'Saved.') + (it.ai ? (it.ai.error ? ' AI pick failed: ' + it.ai.error
          : ' AI pick: ' + (it.ai.kind === 'original' ? 'keep the original' : ((it.versions || []).find(v => v.kind === it.ai.kind) || { label: it.ai.kind }).label) + '. ' + (it.ai.reason || '')) : '')
        : it.state === 'skipped' ? 'Unchanged: ' + (it.note || '')
        : it.state === 'error' ? 'Failed: ' + (it.error || '')
        : 'Not done (stopped)';
      list.appendChild(qRow(it.name, it.path, what, it.state === 'error', it.state === 'done' ? 'Compare' : '',
        () => dbOpen({ id: it.id, path: it.path }, 'review')));
    });
    if (t.c.queued) {
      const more = document.createElement('div');
      more.className = 'q-line q-mute';
      more.textContent = `${t.c.queued.toLocaleString()} more waiting.`;
      list.appendChild(more);
    }
  }
  // Every finished batch, newest first (Deblur::batchSummary): Review opens it, × takes it off the list.
  const hl = $('#qHistList');
  hl.textContent = '';
  hist.forEach(h => {
    const steps = (h.steps || []).map(s => QB_STEP[s] || s).join(', ');
    const what = `${QB_ENGINE[h.engine] || h.engine}: ${steps}. ${h.done.toLocaleString()} fixed`
      + (h.skipped ? `, ${h.skipped} unchanged` : '') + (h.error ? `, ${h.error} failed` : '') + (h.not_done ? `, ${h.not_done} not done` : '')
      + (h.replaced ? `; ${h.replaced} replaced` : '') + (h.kept ? `; ${h.kept} kept as they were` : '')
      + (h.waiting ? `; ${h.waiting} waiting for your choice` : (h.done ? '; nothing waiting' : '')) + '.';
    hl.appendChild(qRow(qWhen(h.started), 'Batch started ' + qWhen(h.started), what, false, h.done ? 'Review' : '',
      () => rvOpen(h.id, h.started), () => qClear({ batch: h.id })));
  });
  const jobs = $('#qJobs');
  jobs.textContent = '';
  (d.jobs || []).forEach(j => jobs.appendChild(qRow(j.name, j.path, qJobText(j), !!j.error && !j.saved, j.path ? 'Open' : '',
    () => dbOpen({ id: j.id, path: j.path }, j.kind.startsWith('up_') ? 'enlarge' : 'deblur'),
    j.active ? null : () => qClear({ job: { id: j.id, kind: j.kind } }))));
  $('#qClearJobsBtn').hidden = !(d.jobs || []).some(j => !j.active);
  if (!jobs.childNodes.length) {
    jobs.innerHTML = '<div class="q-line q-mute"></div>';
    jobs.firstChild.textContent = 'Nothing in the last day. Fix blur and Enlarge (photo view, or Clean up) show up here while they work.';
  }
  const ix = d.indexing || {};
  $('#qIndex').textContent = ix.pending
    ? `${Number(ix.pending).toLocaleString()} photos waiting to be described` + (ix.running ? ' (in progress).' : ' (not running now).')
    : 'Nothing waiting: every photo is described.';
}

function qBadge(n) {
  const el = $('#queueBadge');
  el.hidden = !n;
  el.textContent = n ? String(n) : '';
  $('#queueBtn').setAttribute('aria-label', n ? `Queue, ${n} in progress` : 'Queue');
}

async function qTick() {
  clearTimeout(qs.timer);
  const open = $('#queueDlg').open;
  try {
    const d = await api('queue_status');
    if (open) qRender(d); else qBadge(d.active || 0);
    // Say when a batch finishes while the page is open.
    const b = d.batch, key = b ? b.id + '|' + b.state : '';
    if (b && qs.lastBatch === b.id + '|running' && b.state !== 'running') toast('Batch ' + (b.state === 'done' ? 'finished' : 'stopped') + ': ' + qBatchText(b).line);
    qs.lastBatch = key;
  } catch (e) { if (open) $('#qSub').textContent = e.message; }
  qs.timer = setTimeout(qTick, open ? 2000 : 10000);
}
function qOpen() {
  if (!$('#queueDlg').open) $('#queueDlg').showModal();
  qTick();
}
$('#queueBtn').addEventListener('click', qOpen);
$('#qClose').addEventListener('click', () => $('#queueDlg').close());
$('#queueDlg').addEventListener('keydown', e => e.stopPropagation());
$('#queueDlg').addEventListener('close', () => { qs.stopArmed = false; qTick(); });
$('#qClearJobsBtn').addEventListener('click', () => qClear({ jobs: 'finished' }));
$('#qStopBtn').addEventListener('click', async () => {
  if (!qs.stopArmed) { qs.stopArmed = true; $('#qStopBtn').textContent = 'Click again to stop'; return; }
  qs.stopArmed = false;
  try { await api('batch_cancel', { body: {} }); } catch (e) { toast(e.message, 'err'); }
  qTick();
});
setTimeout(qTick, 1500);

// ---- Batch review: every photo of the batch with its versions; choose, then replace ----
// Clicking a version chooses it to replace that photo's original (click the original to keep it).
// "Replace the originals" takes two clicks, the first turning it red for 8 seconds, as everywhere.
const rv = { page: 0, data: null, choices: new Map(), touched: new Set(), armed: false, timer: null, busy: false, all: false, batch: '' };
function rvThumb(id, v, label, kind, chosen, disabled, onClick) {
  const b = document.createElement('button');
  b.type = 'button';
  b.className = 'rv-pick';
  b.dataset.kind = kind;
  b.setAttribute('aria-pressed', chosen ? 'true' : 'false');
  b.disabled = disabled;
  const cap = document.createElement('span');
  cap.textContent = label;
  if (id) {
    const img = document.createElement('img');
    img.loading = 'lazy';
    img.alt = '';
    img.src = 'thumb.php?id=' + encodeURIComponent(id) + (v ? '&v=' + v : '');
    b.append(img, cap);
  } else {
    const ph = document.createElement('span');
    ph.className = 'rv-missing';
    ph.textContent = 'No longer on disk';
    b.append(ph, cap);
  }
  b.addEventListener('click', onClick);
  return b;
}
function rvRender() {
  const d = rv.data, body = $('#rvBody');
  body.textContent = '';
  if (!d || !d.items.length) {
    body.innerHTML = '<div class="q-line q-mute"></div>';
    body.firstChild.textContent = d && d.resolved && !rv.all
      ? `Every photo in this batch is decided: ${d.replaced.toLocaleString()} replaced, ${d.kept.toLocaleString()} kept as they were. Untick “Only the ones waiting for a choice” to see them.`
      : 'No finished photos in this batch yet.';
  }
  (d ? d.items : []).forEach(it => {
    const row = document.createElement('div');
    row.className = 'rv-row';
    const head = document.createElement('div');
    head.className = 'rv-head';
    const name = document.createElement('span');
    name.className = 'rv-name';
    name.textContent = it.name;
    name.title = it.path;
    head.appendChild(name);
    const done = it.replaced;
    if (it.kept && !done) {
      const k = document.createElement('span');
      k.className = 'rv-done';
      k.textContent = '✓ Kept as it was';
      head.appendChild(k);
    } else if (done) {
      const ok = document.createElement('span');
      ok.className = 'rv-done';
      ok.textContent = '✓ Replaced with the ' + ((l => l.charAt(0).toLowerCase() + l.slice(1))((it.versions.find(v => v.kind === done.kind) || { label: 'chosen' }).label)) + ' version' + (done.auto ? ' (the AI\'s pick, automatically)' : '');
      head.appendChild(ok);
    }
    if (done || it.kept) {
      // Decided, but not final: Compare switches to another version or restores the original.
      const cmp = document.createElement('button');
      cmp.type = 'button';
      cmp.textContent = done ? 'Change or restore…' : 'Compare large';
      cmp.title = done ? 'Open Compare: use another version, or put the original back (Restore the original)' : 'Open Compare';
      cmp.setAttribute('aria-label', cmp.textContent + ': ' + it.name);
      cmp.addEventListener('click', () => dbOpen({ id: it.id, path: it.path }, 'review'));
      head.appendChild(cmp);
    } else {
      const cmp = document.createElement('button');
      cmp.type = 'button';
      cmp.textContent = 'Compare large';
      cmp.setAttribute('aria-label', 'Compare large: ' + it.name);
      cmp.addEventListener('click', () => dbOpen({ id: it.id, path: it.path }, 'review'));
      head.appendChild(cmp);
    }
    const thumbs = document.createElement('div');
    thumbs.className = 'rv-thumbs';
    const pick = kind => { rv.touched.add(it.id); if (kind) rv.choices.set(it.id, kind); else rv.choices.delete(it.id); rvDisarm(); rvRender(); };
    const chosen = rv.choices.get(it.id) || '';
    const ai = it.ai && !it.ai.error ? it.ai : null;
    const mark = kind => (ai && ai.kind === kind ? ' ★ AI pick' : '') + (ai && (ai.distorted || []).includes(kind) ? ' ⚠ faces distorted (AI)' : '');
    if (done) {
      // The chosen version became the photo (its copy moved into the photo's place), and the
      // original waits in the Originals folder: show both, and the other versions; each opens Compare.
      const open = () => dbOpen({ id: it.id, path: it.path }, 'review');
      const inUse = it.versions.find(v => v.kind === done.kind);
      thumbs.appendChild(rvThumb(it.id, it.v, 'In use now: ' + (inUse ? inUse.label : 'chosen version') + (it.width ? ` · ${it.width}×${it.height}` : '') + mark(done.kind),
        done.kind, true, false, open));
      if (it.original) thumbs.appendChild(rvThumb(it.original.id, it.original.v, 'Original, kept in the Originals folder' + (it.original.width ? ` · ${it.original.width}×${it.original.height}` : ''),
        '', false, false, open));
      it.versions.filter(v => v.kind !== done.kind).forEach(v => thumbs.appendChild(rvThumb(v.exists ? v.saved_id : '', v.v,
        v.label + (v.width ? ` · ${v.width}×${v.height}` : '') + mark(v.kind), v.kind, false, false, open)));
    } else {
      thumbs.appendChild(rvThumb(it.id, it.v, 'Original' + (it.width ? ` · ${it.width}×${it.height}` : '') + (chosen ? '' : ' · keep'),
        '', !chosen, false, () => pick('')));
      it.versions.forEach(v => thumbs.appendChild(rvThumb(v.exists ? v.saved_id : '', v.v, v.label + (v.width ? ` · ${v.width}×${v.height}` : '') + (v.smaller ? ' · smaller than the original' : '') + mark(v.kind),
        v.kind, chosen === v.kind, !v.exists, () => pick(v.kind))));
    }
    row.append(head, thumbs);
    if (it.ai) {
      const why = document.createElement('div');
      why.className = 'q-line q-mute';
      why.textContent = it.ai.error ? 'AI pick failed: ' + it.ai.error
        : (it.ai.kind === 'original' ? 'AI pick: keep the original. '
          : it.versions.some(v => v.kind === it.ai.kind && v.smaller) ? 'AI pick (smaller than the original, so yours to choose): '
          : 'AI pick (chosen for you unless you change it): ') + (it.ai.reason || '');
      row.appendChild(why);
    }
    body.appendChild(row);
  });
  const pages = d ? Math.max(1, Math.ceil(d.total / d.per)) : 1;
  $('#rvPage').textContent = d ? `Page ${d.page + 1} of ${pages} (${d.total.toLocaleString()} photos)` : '';
  $('#rvPrev').disabled = !d || d.page <= 0;
  $('#rvNext').disabled = !d || d.page >= pages - 1;
  $('#rvSub').textContent = d ? `${(d.pending + d.resolved).toLocaleString()} ${d.pending + d.resolved === 1 ? 'photo' : 'photos'}: ${d.pending.toLocaleString()} waiting for your choice, ${d.replaced.toLocaleString()} replaced, ${d.kept.toLocaleString()} kept as they were.`
    + (d.pending ? ' Click a version to choose it, or the original to keep it.' : '') + (d.resolved ? ' “Change or restore…” on a decided photo opens Compare.' : '') : '';
  rvFoot();
}
// The photos waiting for a decision that no version is chosen for (all pages).
const rvUnchosen = () => (rv.data ? rv.data.pending_ids : []).filter(id => !rv.choices.has(id));
function rvFoot() {
  const n = rv.choices.size, b = $('#rvReplace'), d = rv.data;
  $('#rvAllAi').hidden = !d || !d.ai_picks.length;
  $('#rvAllAi').disabled = rv.busy;
  if (!$('#rvAllAi').classList.contains('confirm-armed')) $('#rvAllAi').textContent = `Use every AI pick (${d ? d.ai_picks.length.toLocaleString() : 0})`;
  const rest = rvUnchosen().length;
  $('#rvKeepRest').hidden = !rest;
  $('#rvKeepRest').disabled = rv.busy;
  if (!$('#rvKeepRest').classList.contains('confirm-armed')) $('#rvKeepRest').textContent = `Keep the rest (${rest.toLocaleString()})`;
  $('#rvOnlyRow').hidden = !d || !d.resolved;
  $('#rvOnlyWaiting').checked = !rv.all;
  $('#rvOnlyText').textContent = `Only the ones waiting for a choice (${d ? d.pending.toLocaleString() : 0})`;
  $('#rvChosen').textContent = n ? `${n.toLocaleString()} ${n === 1 ? 'original' : 'originals'} to replace` : 'Nothing chosen';
  b.disabled = !n || rv.busy;
  $('#rvClear').disabled = !n || rv.busy;
  b.classList.toggle('confirm-armed', rv.armed);
  b.textContent = rv.armed ? `Confirm: replace ${n} ${n === 1 ? 'original' : 'originals'}` : (n > 1 ? `Replace ${n} originals` : 'Replace the original');
}
function rvDisarm() { clearTimeout(rv.timer); rv.armed = false; rvFoot(); }
async function rvLoad(page) {
  try {
    rv.data = await api('batch_review', { qs: 'page=' + page + (rv.all ? '&all=1' : '') + (rv.batch ? '&batch=' + rv.batch : '') });
    // The AI's picks start out chosen; whatever the user clicks wins.
    rv.data.items.forEach(it => {
      if (rv.touched.has(it.id) || it.replaced || !it.ai || it.ai.error || it.ai.kind === 'original') return;
      if (it.versions.some(v => v.kind === it.ai.kind && v.exists && !v.smaller)) rv.choices.set(it.id, it.ai.kind);
    });
    rv.page = rv.data.page;
  } catch (e) { $('#rvSub').textContent = e.message; }
  rvRender();
  $('#rvBody').scrollTop = 0;
}
// $batch: an earlier batch's id (Queue's Earlier batches), or none for the current batch.
function rvOpen(batch = '', started = 0) {
  rv.batch = typeof batch === 'string' ? batch : '';
  $('#rvTitle').textContent = rv.batch ? 'Review batch results: ' + qWhen(started) : 'Review batch results';
  rv.choices.clear();
  rv.touched = new Set();
  rv.all = true;   // every photo, the ones waiting for a choice first (1.0.41)
  rvDisarm();
  $('#reviewDlg').showModal();
  rvLoad(0);
}
$('#rvReplace').addEventListener('click', async () => {
  const n = rv.choices.size;
  if (!n || rv.busy) return;
  if (!rv.armed) {
    rv.armed = true;
    rvFoot();
    $('#rvSub').textContent = `Click the red button within 8 seconds to replace ${n} ${n === 1 ? 'original' : 'originals'} with the chosen versions: each version takes its photo's name, description and place, and each original is kept in its folder's Originals folder under its own name (Clean up's “Versions & originals” list deletes them in bulk when you choose).`;
    rv.timer = setTimeout(() => { rv.armed = false; rvRender(); }, 8000);
    return;
  }
  rvDisarm();
  await rvApply([...rv.choices].map(([id, kind]) => ({ id, kind })));
});
// Replace each photo's original with its chosen version, five at a time (Deblur::batchReplace);
// each original is kept beside its photo.
async function rvApply(all) {
  if (!all.length || rv.busy) return;
  rv.busy = true;
  rvFoot();
  let ok = 0, changed = false;
  const failed = [];
  for (let i = 0; i < all.length; i += 5) {
    $('#rvChosen').textContent = `Replacing ${Math.min(i + 5, all.length)} of ${all.length}…`;
    try {
      const r = await api('batch_replace', { body: { choices: all.slice(i, i + 5), batch: rv.batch || undefined } });
      r.results.forEach(x => {
        if (!x.ok) { failed.push(x); return; }
        ok++;
        rv.choices.delete(x.id);
        const at = lastResults.findIndex(y => y.id === x.id);
        if (at >= 0) { Object.assign(lastResults[at], x.image); changed = true; }
        if (x.removed_copy) { lastResults = lastResults.filter(y => y.id !== x.removed_copy); changed = true; }
      });
      if (r.stats) setStats(r.stats);
    } catch (e) { failed.push({ error: e.message }); break; }
  }
  rv.busy = false;
  if (changed) renderResults(lastResults);
  toast(`Replaced ${ok} ${ok === 1 ? 'original' : 'originals'}; each original is kept in its folder's Originals folder, listed in Clean up's “Versions & originals”.` + (failed.length ? ` ${failed.length} failed: ${failed[0].error}` : ''), failed.length ? 'err' : 'ok', 8000);
  await rvLoad(rv.page);
}
$('#rvClear').addEventListener('click', () => { rv.choices.clear(); rvDisarm(); rvRender(); });
// Every AI pick, on every page, used at once: the first click asks (red), the second replaces.
$('#rvAllAi').addEventListener('click', () => {
  const b = $('#rvAllAi'), picks = rv.data ? rv.data.ai_picks : [];
  if (!picks.length || rv.busy) return;
  armedClick(b, `Confirm: replace ${picks.length.toLocaleString()} ${picks.length === 1 ? 'original' : 'originals'} with the AI's picks`, async () => {
    picks.forEach(p => rv.choices.set(p.id, p.kind));
    await rvApply(picks.map(p => ({ id: p.id, kind: p.kind })));
  });
});
// The photos with no version chosen keep their originals and leave the list.
$('#rvKeepRest').addEventListener('click', () => {
  const b = $('#rvKeepRest'), ids = rvUnchosen();
  if (!ids.length || rv.busy) return;
  armedClick(b, `Confirm: keep ${ids.length.toLocaleString()} as they are`, async () => {
    rv.busy = true;
    try {
      const r = await api('batch_keep', { body: { ids, batch: rv.batch || undefined } });
      toast(`${r.kept.toLocaleString()} ${r.kept === 1 ? 'photo keeps its original' : 'photos keep their originals'}; they are off the list.`, 'ok');
    } catch (e) { toast(e.message, 'err'); }
    rv.busy = false;
    await rvLoad(0);
  });
});
$('#rvOnlyWaiting').addEventListener('change', () => { rv.all = !$('#rvOnlyWaiting').checked; rvDisarm(); rvLoad(0); });
$('#rvPrev').addEventListener('click', () => { rvDisarm(); rvLoad(rv.page - 1); });
$('#rvNext').addEventListener('click', () => { rvDisarm(); rvLoad(rv.page + 1); });
$('#rvClose').addEventListener('click', () => $('#reviewDlg').close());
$('#reviewDlg').addEventListener('keydown', e => e.stopPropagation());
$('#reviewDlg').addEventListener('close', () => { rvDisarm(); });
$('#qReviewBtn').addEventListener('click', () => rvOpen());   // the running batch

// ---- Clean up: fix the selected photos in a batch ----
const B_DEFAULT = { blurry: ['deblur'], exposure: ['color'], small: ['enlarge'] };
const bs = { src: 'cu' };   // where the selection comes from: Clean up's list ('cu') or the main grid ('grid')
function bSelected() {
  const ids = bs.src === 'grid' ? [...selectedIds] : [...cu.sel[cu.tab]];
  const rows = new Map((bs.src === 'grid' ? lastResults : (cu.lists[cu.tab] || [])).map(r => [r.id, r]));
  return { ids, rows: ids.map(id => rows.get(id) || { id }) };
}
// A rough time from each photo's size: on this PC a blur fix takes about 6 s per 448 px tile,
// an enlargement about 0.25 s per 112 px tile, colour a few seconds.
const bEngine = () => (document.querySelector('input[name="bEngine"]:checked') || {}).value || 'local';
function bSetEngine(v) { document.querySelectorAll('input[name="bEngine"]').forEach(r => { r.checked = r.value === v; }); }
// fal.ai services for a Quick batch with blur removal (lib/Deblur.php FAL_SERVICES), as ticked.
function bFal() {
  if (bEngine() !== 'quick' || !$('#bDeblur').checked) return [];
  return [['#bFalSeedvr', 'seedvr'], ['#bFalTopaz', 'topaz']].filter(([c]) => $(c).checked && !$(c).disabled).map(([, k]) => k);
}
function bEstimate() {
  const { ids, rows } = bSelected();
  const engine = bEngine(), o = bs.opts || {};
  // Where each fix runs, the way chosen.
  const where = { local: '· on this PC', cloud: '· by cloud AI', chain: '· on this PC, then cloud AI', quick: '· by cloud AI, after colour' }[engine];
  $('#bWhereDeblur').textContent = where;
  $('#bWhereEnlarge').textContent = engine === 'chain' ? '· on this PC and by cloud AI' : engine === 'quick' ? '· on this PC, from the original' : where;
  $('#bAllOrder').textContent = engine === 'quick' ? '(correct colour, then remove blur by cloud AI, which enlarges too; without blur removal, enlarge the small ones on this PC)' : '(remove blur, then correct colour, then enlarge the small ones)';
  // Where blur removal and enlarging run (quick: blur by cloud AI only, enlarging on this PC only).
  const local = engine !== 'cloud' && engine !== 'quick', cloud = engine !== 'local';
  const upLocal = engine !== 'cloud', upCloud = engine === 'cloud' || engine === 'chain';
  const cloudSide = o.cloud_side || 2048;
  let s = 0, calls = 0, cost = 0, big = 0, falCalls = 0, falCost = 0;
  const fal = bFal();
  $('#bFalRow').hidden = engine !== 'quick';
  ['#bFalSeedvr', '#bFalTopaz'].forEach(c => { $(c).disabled = !o.fal || !$('#bDeblur').checked; });
  $('#bFalNote').textContent = !o.fal ? '(needs a fal.ai API key: Settings > Fix blur)' : !$('#bDeblur').checked ? '(with Remove blur ticked)' : '';
  rows.forEach(r => {
    const w = r.width || 1600, h = r.height || 1200;
    const over = cloud && w * h > (o.cloud_2k_pixels || 4300000);   // over 2K: left out of cloud AI (lib/Deblur.php)
    if (over) big++;
    const many = ['#bDeblur', '#bColor', '#bEnlarge'].filter(x => $(x).checked).length > 1;   // each on its own, and all together
    if ($('#bDeblur').checked) {
      if (local) s += Math.ceil(w / 448) * Math.ceil(h / 448) * 6;
      if (cloud && !over) { s += 30; calls++; cost += o.cloud_price || 0.05; }
      const px = w * h;
      if (fal.includes('seedvr') && !over && px <= (o.seedvr_max_pixels || 3200000)) {
        const k = Math.min(10, Math.max(1, (o.seedvr_side || 2400) / Math.max(w, h)));
        s += 20; falCalls++; falCost += px * k * k / 1e6 * (o.seedvr_price_mp || 0.001);
      }
      if (fal.includes('topaz') && over) { s += 60; falCalls++; falCost += Math.ceil(px / 4e6) * (o.topaz_price_4mp || 0.08); }
    }
    if ($('#bColor').checked) s += many ? 6 : 3;
    if ($('#bEnlarge').checked) {
      if (upLocal && Math.max(w, h) <= DB_ENLARGE_MAX) s += Math.ceil(w / 112) * Math.ceil(h / 112) * 0.25 * (many && !(engine === 'quick' && $('#bDeblur').checked) ? 2 : 1);
      if (upCloud && Math.max(w, h) < cloudSide) { s += 30 * (engine === 'cloud' && many ? 2 : 1); calls += engine === 'cloud' && many ? 2 : 1; cost += (o.up_cloud_price || 0.05) * (engine === 'cloud' && many ? 2 : 1); }
    }
  });
  $('#bEngineNote').textContent = engine === 'local'
    ? 'Free: everything runs on this PC; nothing is sent anywhere.'
    : (engine === 'quick' ? 'Colour is corrected on this PC in seconds, then cloud AI (Google\x27s Gemini) removes the blur from that and draws it at about 2,500 pixels, so a small photo comes back larger too. The slow blur fix on this PC does not run, and the AI\x27s result is not enlarged again (in testing that made faces waxy).'
      : engine === 'chain' ? 'Removes blur on this PC first, then cloud AI redraws that result; small photos are enlarged both ways. Every version is kept, to compare.'
      : 'Removing blur and enlarging go to Google\'s Gemini (the photo is sent, as with "Try cloud AI"). Colour correction stays on this PC.')
      + ` Cloud AI: about ${calls.toLocaleString()} ${calls === 1 ? 'request' : 'requests'}, about $${cost.toFixed(2)}, billed to your Google account.`
      + (falCalls ? ` fal.ai: about ${falCalls.toLocaleString()} ${falCalls === 1 ? 'request' : 'requests'}, about $${Math.max(0.01, falCost).toFixed(2)}, billed to your fal.ai account.` : '')
      + (big && engine !== 'local' ? (fal.includes('topaz')
          ? ` ${big.toLocaleString()} ${big === 1 ? 'photo is' : 'photos are'} over 2K: Gemini would return ${big === 1 ? 'it' : 'them'} smaller, so Topaz Recover fixes ${big === 1 ? 'it' : 'them'} instead, at full size.`
          : ` ${big.toLocaleString()} ${big === 1 ? 'photo is' : 'photos are'} over 2K: cloud AI would return ${big === 1 ? 'it' : 'them'} smaller, so the batch leaves ${big === 1 ? 'it' : 'them'} out of cloud AI. Choose the ones worth it in Compare (sent at 4K)${engine === 'quick' && o.fal ? ', or tick Topaz Recover' : ''}.`) : '');
  const ticked = ['#bDeblur', '#bColor', '#bEnlarge'].filter(x => $(x).checked).length;
  $('#bAll').checked = ticked === 3;
  $('#bAll').indeterminate = ticked > 0 && ticked < 3;
  const any = ticked > 0;
  $('#bEstimate').textContent = any ? 'Rough time: ' + (s < 90 ? 'about a minute.' : s < 5400 ? `about ${Math.round(s / 60)} minutes.` : `about ${(s / 3600).toFixed(1)} hours.`) : 'Tick at least one fix.';
  $('#bStart').disabled = !any;
  // The AI pick: one Claude Haiku request per photo, about $0.002 (images ~1,000 tokens each at $0.10 per million).
  if ($('#bAi').checked && !$('#bAi').disabled && ids.length) {
    $('#bEstimate').textContent += ` AI pick: about $${Math.max(0.01, ids.length * 0.002).toFixed(2)} for ${ids.length.toLocaleString()} ${ids.length === 1 ? 'photo' : 'photos'}, billed to your Anthropic account.`;
  }
}
function bOpen(src) {
  bs.src = src;
  const { ids } = bSelected();
  if (!ids.length) return;
  const def = src === 'cu' ? (B_DEFAULT[cu.tab] || []) : [];
  $('#bDeblur').checked = def.includes('deblur');
  $('#bColor').checked = def.includes('color');
  $('#bEnlarge').checked = def.includes('enlarge');
  $('#bCount').textContent = `${ids.length.toLocaleString()} ${ids.length === 1 ? 'photo' : 'photos'} selected. Fixes to make, in this order:`;
  $('#bAi').checked = false;
  const saved = prefs.get('pf.batchEngine');
  const chosen = ['local', 'chain', 'cloud', 'quick'].includes(saved);
  bSetEngine(chosen ? saved : 'local');
  $('#bAi').disabled = true;
  api('batch_ai_available').then(r => {
    bs.opts = r;
    // Cloud AI needs the Google Gemini key (the one Fix blur's "Try cloud AI" uses).
    ['chain', 'cloud', 'quick'].forEach(v => { document.querySelector(`input[name="bEngine"][value="${v}"]`).disabled = !r.cloud; });
    if (!r.cloud && bEngine() !== 'local') bSetEngine('local');
    // Nothing chosen yet: the recommended way when cloud AI is set up (1.0.36).
    else if (r.cloud && !chosen) bSetEngine('quick');
    $('#bFalSeedvr').checked = !!r.fal && prefs.get('pf.batchSeedvr') !== '0';
    $('#bFalTopaz').checked = !!r.fal && prefs.get('pf.batchTopaz') !== '0';
    $('#bAi').disabled = !r.available;
    $('#bAi').checked = !!r.available;
    $('#bAuto').checked = prefs.get('pf.batchAuto') !== '0';
    $('#bAuto').disabled = !$('#bAi').checked || $('#bAi').disabled;
    $('#bAiNote').textContent = r.available
      ? '(Claude compares every version, checking close-ups of faces for distortion; uses the Claude key that describes your photos)'
      : '(needs Claude as the AI that describes your photos, with its API key: Settings)';
    bEstimate();
  }).catch(() => {});
  $('#bStatus').textContent = '';
  $('#bStart').disabled = false;
  bEstimate();
  $('#batchDlg').showModal();
}
['#bDeblur', '#bColor', '#bEnlarge', '#bAi'].forEach(s => $(s).addEventListener('change', bEstimate));
document.querySelectorAll('input[name="bEngine"]').forEach(r => r.addEventListener('change', () => { prefs.set('pf.batchEngine', bEngine()); bEstimate(); }));
$('#bAuto').addEventListener('change', () => prefs.set('pf.batchAuto', $('#bAuto').checked ? '1' : '0'));
[['#bFalSeedvr', 'pf.batchSeedvr'], ['#bFalTopaz', 'pf.batchTopaz']].forEach(([c, k]) => $(c).addEventListener('change', () => { prefs.set(k, $(c).checked ? '1' : '0'); bEstimate(); }));
$('#bAi').addEventListener('change', () => { $('#bAuto').disabled = !$('#bAi').checked || $('#bAi').disabled; });
$('#bAll').addEventListener('change', () => {
  ['#bDeblur', '#bColor', '#bEnlarge'].forEach(s => { $(s).checked = $('#bAll').checked; });
  bEstimate();
});
$('#cuFixSelBtn').addEventListener('click', () => bOpen('cu'));
$('#selFixBtn').addEventListener('click', () => bOpen('grid'));

// ==== Share: Windows' share window, a download or the clipboard (lib/Share.php makes the copies) ====
// The share window gets the files themselves (navigator.share), fetched as soon as the set is
// ready: a share must start straight from the click, so there is no time to fetch them then.
// Edge and Chrome hand Windows at most 10 files and 50 MB at once (Chromium's share service).
const SH_MAX_FILES = 10, SH_MAX_BYTES = 50 * 1024 * 1024;
const sh = { ids: [], set: null, files: null, seq: 0, madeAt: 0 };
function shOpen(ids, rows) {
  if (!ids.length) return;
  sh.ids = ids;
  sh.set = null;
  sh.files = null;
  const n = ids.length;
  $('#shTitle').textContent = n === 1 ? 'Share this photo' : `Share ${n.toLocaleString()} photos`;
  const th = $('#shThumbs');
  th.innerHTML = '';
  rows.slice(0, 12).forEach(r => {
    const img = document.createElement('img');
    img.src = 'thumb.php?id=' + encodeURIComponent(r.id) + (r.v ? '&v=' + r.v : '');
    img.alt = '';
    img.title = cuBase(r.path);
    th.appendChild(img);
  });
  if (n > 12) th.insertAdjacentHTML('beforeend', `<span>and ${(n - 12).toLocaleString()} more</span>`);
  $('#shSize').value = prefs.get('pf.shareSize') === 'small' ? 'small' : 'full';
  $('#shLoc').checked = prefs.get('pf.shareLoc') === '1';
  $('#shCopy').hidden = n !== 1 || !window.ClipboardItem;
  $('#shDownload').textContent = n === 1 ? 'Download' : 'Download (.zip)';
  $('#shareDlg').showModal();
  shPrepare();
}
function shButtons(ready) {
  const k = ready && sh.set ? sh.set.files.length : 0;
  $('#shShare').disabled = !(ready && sh.files);
  $('#shDownload').disabled = !k;
  $('#shCopy').disabled = k !== 1;
  $('#shFacebook').disabled = !k;
  // Phone Link's Messages adds pictures (its Image button), so a set with a video is not texted.
  const video = k && sh.set.files.some(f => /^video\//.test(f.type));
  $('#shText').disabled = !k || video;
  $('#shText').title = video
    ? 'Phone Link\'s Messages adds pictures only: share videos with Share…, Facebook or Download'
    : 'Save smaller copies to your Downloads folder and open Phone Link\'s Messages, to add them to a text (Image, then Browse this PC)';
}
const shUrl = (n, dl) => `api.php?action=share_file&token=${sh.set.token}&n=${n}${dl ? '&download=1' : ''}`;
async function shPrepare() {
  const seq = ++sh.seq;
  sh.set = null;
  sh.files = null;
  shButtons(false);
  $('#shStatus').textContent = '';
  const small = $('#shSize').value === 'small', loc = $('#shLoc').checked;
  const n = sh.ids.length;
  $('#shInfo').textContent = 'Getting ' + (n === 1 ? 'the photo' : n.toLocaleString() + ' photos') + ' ready' + (small ? ' (making smaller copies)' : '') + '…';
  try {
    const set = await api('share_prepare', { body: { ids: sh.ids, small, location: loc } });
    if (seq !== sh.seq) return;
    sh.set = set;
    sh.madeAt = Date.now();
    const k = set.files.length;
    let info = k ? `${k.toLocaleString()} ${k === 1 ? 'photo' : 'photos'}, ${csBytes(set.bytes)}` : '';
    if (small && k) {
      const kept = set.files.filter(f => !f.smaller).length;
      if (kept) info += ` (${kept === k ? (k === 1 ? 'it goes' : 'all go') : kept.toLocaleString() + (kept === 1 ? ' goes' : ' go')} full size: already ${set.small_side.toLocaleString()} pixels or less, or a TIFF or GIF)`;
    }
    if (!loc && k) info += '. Location taken out.';
    if (set.skipped.length) {
      $('#shStatus').textContent = 'Left out: ' + set.skipped.map(s => `${s.name} (${s.reason})`).join('; ');
    }
    if (!k) { $('#shInfo').textContent = ''; shButtons(true); return; }
    const canFiles = !!(navigator.canShare && window.File);
    let why = '';
    if (!canFiles) why = 'This browser cannot open Windows\' share window; use Download or Copy.';
    else if (k > SH_MAX_FILES) why = `Windows' share window takes up to ${SH_MAX_FILES} photos at a time: select fewer, or use Download for all ${k.toLocaleString()}.`;
    else if (set.bytes > SH_MAX_BYTES) why = 'Windows\' share window takes up to 50 MB at a time: choose Smaller copies, or use Download.';
    else {
      $('#shInfo').textContent = info + ' Loading…';
      const files = await Promise.all(set.files.map(async f => {
        const r = await fetch(shUrl(f.n));
        if (!r.ok) throw new Error('Could not load ' + f.name + ' (HTTP ' + r.status + ')');
        return new File([await r.blob()], f.name, { type: f.type });
      }));
      if (seq !== sh.seq) return;
      if (navigator.canShare({ files })) sh.files = files;
      else why = 'Windows\' share window does not take these files; use Download.';
    }
    $('#shInfo').textContent = info + (why ? ' ' + why : '');
    shButtons(true);
  } catch (e) {
    if (seq !== sh.seq) return;
    $('#shInfo').textContent = '';
    $('#shStatus').textContent = e.message;
    shButtons(!!sh.set);
  }
}
// A set lasts an hour on the server; one that old is made again before a download.
async function shFresh() {
  if (sh.set && Date.now() - sh.madeAt < 45 * 60e3) return true;
  await shPrepare();
  return !!(sh.set && sh.set.files.length);
}
$('#shShare').addEventListener('click', async () => {
  if (!sh.files) return;
  try {
    await navigator.share({ files: sh.files, title: sh.files.length === 1 ? sh.files[0].name : `${sh.files.length} photos` });
    $('#shareDlg').close();
    toast(sh.ids.length === 1 ? 'Photo shared.' : 'Photos shared.', 'ok');
  } catch (e) {
    if (e.name === 'AbortError') return;   // the share window was closed without choosing an app
    $('#shStatus').textContent = 'Could not open Windows\' share window: ' + e.message + '. Use Download instead.';
  }
});
$('#shDownload').addEventListener('click', async () => {
  if (!(await shFresh())) return;
  const many = sh.set.files.length > 1;
  const a = document.createElement('a');
  a.href = many ? `api.php?action=share_zip&token=${sh.set.token}` : shUrl(0, true);
  a.download = '';
  document.body.appendChild(a);
  a.click();
  a.remove();
  $('#shInfo').textContent = many ? 'Making the .zip; it goes to your Downloads folder.' : 'Downloading to your Downloads folder.';
});
// Facebook and text messages take photos only from a file on this PC: facebook.com from its own
// Photo/video picker, Phone Link's Messages from its Image button > Browse this PC (Microsoft:
// a photo cannot be pasted into a text). So both save the photos to Downloads, each as its own
// file (a .zip would have to be opened first), and open the place to add them. The browser asks
// once before it saves several files in a row.
function shSaveEach() {
  sh.set.files.forEach((f, i) => setTimeout(() => {
    const a = document.createElement('a');
    a.href = shUrl(f.n, true);
    a.download = f.name;
    document.body.appendChild(a);
    a.click();
    a.remove();
  }, i * 300));
}
const shWhat = k => k === 1 ? (sh.set.files[0].type.startsWith('video/') ? 'video' : 'photo') : `${k.toLocaleString()} files`;
$('#shFacebook').addEventListener('click', async () => {
  // The tab opens straight from the click (later, the browser would block it).
  window.open('https://www.facebook.com/', '_blank', 'noopener');
  if (!(await shFresh())) return;
  shSaveEach();
  const k = sh.set.files.length;
  $('#shInfo').textContent = `The ${shWhat(k)} ${k === 1 ? 'is' : 'are'} being saved to your Downloads folder. `
    + `In Facebook (a new tab): start a post, choose Photo/video, and pick ${k === 1 ? 'it' : 'them'} from Downloads.`;
});
$('#shText').addEventListener('click', async () => {
  // sms: is Phone Link's (it opens its Messages). It goes first, straight from the click.
  const a = document.createElement('a');
  a.href = 'sms:';
  document.body.appendChild(a);
  a.click();
  a.remove();
  // Texts go as MMS, which keep pictures small: the smaller copies, whatever Size says.
  if ($('#shSize').value !== 'small') {
    $('#shSize').value = 'small';
    await shPrepare();
  } else if (!(await shFresh())) return;
  if (!sh.set || !sh.set.files.length) return;
  shSaveEach();
  const k = sh.set.files.length;
  $('#shInfo').textContent = `Smaller ${k === 1 ? 'copy' : 'copies'} being saved to your Downloads folder. In Phone Link's Messages: start a message (New message), `
    + `choose Image, then Browse this PC, and pick ${k === 1 ? 'it' : 'them'} from Downloads. (If Phone Link did not open, open it from the Start menu.)`;
});
// The clipboard takes a picture as PNG only, so the photo is drawn and converted here. (A copied
// picture carries no metadata, so no location either.)
$('#shCopy').addEventListener('click', async () => {
  if (!sh.set || sh.set.files.length !== 1) return;
  $('#shStatus').textContent = '';
  $('#shInfo').textContent = 'Copying…';
  const png = (async () => {
    const blob = sh.files ? sh.files[0] : await (await fetch(shUrl(0))).blob();
    const bmp = await createImageBitmap(blob);
    const c = document.createElement('canvas');
    c.width = bmp.width;
    c.height = bmp.height;
    c.getContext('2d').drawImage(bmp, 0, 0);
    bmp.close();
    return new Promise((res, rej) => c.toBlob(b => (b ? res(b) : rej(new Error('the picture could not be converted'))), 'image/png'));
  })();
  try {
    await navigator.clipboard.write([new ClipboardItem({ 'image/png': png })]);
    $('#shInfo').textContent = 'Copied. Paste it (Ctrl+V) into an email, a document or a chat.';
  } catch (e) {
    $('#shInfo').textContent = '';
    $('#shStatus').textContent = 'Could not copy: ' + e.message;
  }
});
$('#shSize').addEventListener('change', () => { prefs.set('pf.shareSize', $('#shSize').value); shPrepare(); });
$('#shLoc').addEventListener('change', () => { prefs.set('pf.shareLoc', $('#shLoc').checked ? '1' : '0'); shPrepare(); });
$('#shClose').addEventListener('click', () => $('#shareDlg').close());
$('#shareDlg').addEventListener('close', () => { sh.seq++; sh.files = null; sh.set = null; });
function lbShare() {
  if (lbIndex >= 0 && lastResults[lbIndex]) shOpen([lastResults[lbIndex].id], [lastResults[lbIndex]]);
}
$('#lbShareBtn').addEventListener('click', lbShare);

// ==== People: the faces in your photos, found and compared on this PC (lib/People.php) ====
// The user teaches it: "Who is this?" groups unnamed faces that look like one person; naming a
// group names them (the unticked ones are marked "not them"); each person's page suggests faces
// that look like them, ticked when very alike, and saving names the ticked and marks the rest
// "not them". Names change the photo's People line and search, its description (re-described by
// the indexer) and what Embed metadata writes.
const pe = { tab: 'who', status: null, timer: null, people: [], namesLoaded: false, personId: null, page: 0 };
const peFaceUrl = id => 'api.php?action=people_face&id=' + id;
const peEsc = v => escapeHtml(v == null ? '' : String(v));
const pePlural = (n, one, many) => n.toLocaleString() + ' ' + (n === 1 ? one : many);
const peScanning = s => !!(s && s.scan && ['starting', 'running'].includes(s.scan.state));
const peSettingUp = s => !!(s && s.setup && !s.setup.done && !s.setup.error);

async function peOpen() {
  $('#peopleDlg').showModal();
  await peRefresh(true);
}
async function peRefresh(first) {
  let s;
  try { s = await api('people_status'); } catch (e) { $('#peStatus').textContent = e.message; return; }
  pe.status = s;
  // Opening People finds the faces in new photos by itself (on this PC, no cost).
  if (first && s.ready && s.to_scan > 0 && !peScanning(s)) {
    try { s = await api('people_scan', { body: {} }); pe.status = s; } catch (e) { toast(e.message, 'err'); }
  }
  peShowStatus(s);
  if (!s.ready) peRenderSetup(s);
  else if (first) peRender();
  peSchedule();
}
function peSchedule() {
  clearTimeout(pe.timer);
  if (!$('#peopleDlg').open || !(peScanning(pe.status) || peSettingUp(pe.status))) return;
  pe.timer = setTimeout(async () => {
    const scanning = peScanning(pe.status), setting = peSettingUp(pe.status);
    await peRefresh(false);
    if (setting && pe.status.ready) { await peRefresh(true); return; }   // set up: find the faces
    if (setting) peRenderSetup(pe.status);
    if (scanning && !peScanning(pe.status) && pe.tab === 'who') peRender();   // all found: the groups
  }, 2000);
}
function peShowStatus(s) {
  $('#peCountWho').textContent = s.ready ? s.unnamed.toLocaleString() : '–';
  $('#peCountPeople').textContent = s.ready ? s.people.toLocaleString() : '–';
  const parts = [];
  if (s.ready) {
    parts.push(`${pePlural(s.faces, 'face', 'faces')} in ${(s.photos - s.to_scan).toLocaleString()} of ${pePlural(s.photos, 'photo', 'photos')}`);
    parts.push(`${s.named.toLocaleString()} named`);
    if (s.redescribe) parts.push(`${pePlural(s.redescribe, 'photo', 'photos')} waiting for a new description (Start indexing)`);
  }
  const scan = s.scan || {};
  if (scan.state === 'error') parts.push(scan.error);
  $('#peStatus').textContent = parts.join(' · ');
  const running = peScanning(s);
  $('#peProgress').hidden = !running;
  if (running) {
    const t = Math.max(1, scan.total || 1), d = scan.done || 0;
    $('#peProg').value = Math.round(100 * d / t);
    $('#peProgTxt').textContent = `Finding faces: ${d.toLocaleString()} of ${pePlural(t, 'photo', 'photos')}, ${pePlural(scan.faces || 0, 'face', 'faces')} so far. You can name people meanwhile.`;
  }
  $('#peScanBtn').hidden = !s.ready || running || !s.to_scan;
  $('#peScanBtn').textContent = `Find faces in ${pePlural(s.to_scan || 0, 'new photo', 'new photos')}`;
  $('#peForgetBtn').hidden = !s.ready || !(s.faces || s.people);
}
function peRenderSetup(s) {
  const mb = Math.max(1, Math.round((s.download_bytes || 0) / 1048576));
  const busy = peSettingUp(s);
  $('#peBody').innerHTML = `<div class="pe-intro">
    <p>People finds the faces in your photos and learns who is who from the names you give it. It all runs on this PC; faces are never sent anywhere. (Cloud AI services do not recognise people, by their own rules.)</p>
    <p>Photos that already carry names in their metadata (from digiKam, Lightroom, Picasa or Windows Photo Gallery) teach it from the start.</p>
    <p>When you name people, the AI that describes your photos rewrites those photos' descriptions with the names, and Embed metadata writes the names into the files.</p>
    <p><button type="button" class="primary" id="peSetupBtn"${busy || s.setup_busy ? ' disabled' : ''}>Set up face recognition (download about ${mb} MB)</button></p>
    <p class="pe-n" id="peSetupMsg" role="status"></p></div>`;
  const msg = $('#peSetupMsg');
  if (s.setup_busy) msg.textContent = 'Another download (Fix blur or Enlarge) is running; this can start when it has finished.';
  if (busy) msg.textContent = (s.setup.status === 'installing' ? 'Installing…' : `Downloading ${s.setup.file || ''}: ${Math.round(100 * (s.setup.got || 0) / Math.max(1, s.setup.total || 1))}%`);
  if (s.setup && s.setup.error) msg.textContent = s.setup.error;
  $('#peSetupBtn').addEventListener('click', async () => {
    $('#peSetupBtn').disabled = true;
    try { pe.status = await api('people_setup', { body: {} }); peRenderSetup(pe.status); peSchedule(); }
    catch (e) { msg.textContent = e.message; $('#peSetupBtn').disabled = false; }
  });
}
function peRender() {
  if (!pe.status || !pe.status.ready) { peRenderSetup(pe.status || {}); return; }
  document.querySelectorAll('[data-pe-tab]').forEach(t => t.setAttribute('aria-selected', String(t.dataset.peTab === pe.tab)));
  if (pe.tab === 'who') peRenderGroups();
  else if (pe.personId) peRenderPerson(pe.personId);
  else peRenderPeople();
}
async function peLoadNames(force) {
  if (pe.namesLoaded && !force) return pe.people;
  const r = await api('people_list');
  pe.people = r.people;
  pe.namesLoaded = true;
  $('#pePeopleList').innerHTML = pe.people.map(p => `<option value="${peEsc(p.name)}"></option>`).join('');
  return pe.people;
}
// A face picture with a tick box (a label, so clicking the picture ticks it) and a button that
// opens its photo.
function peTile(f, checked) {
  const l = document.createElement('label');
  l.className = 'pe-face';
  l.dataset.face = f.id;
  l.dataset.image = f.image_id;
  l.innerHTML = `<img loading="lazy" alt="" src="${peFaceUrl(f.id)}"><input type="checkbox"${checked ? ' checked' : ''} aria-label="This face"><button type="button" class="pe-open" title="Open the photo" aria-label="Open the photo">⤢</button>`;
  l.querySelector('.pe-open').addEventListener('click', e => {
    e.preventDefault();
    e.stopPropagation();
    peOpenPhoto(f.image_id, [...l.parentElement.querySelectorAll('.pe-face')].map(x => x.dataset.image));
  });
  return l;
}
const peTicked = (box, on = true) => [...box.querySelectorAll('.pe-face')].filter(l => l.querySelector('input').checked === on).map(l => +l.dataset.face);
async function peOpenPhoto(imageId, all) {
  try {
    const r = await api('people_photos', { body: { ids: [...new Set(all)] } });
    const idx = r.results.findIndex(x => x.id === imageId);
    if (idx >= 0) cuOpenLightbox(r.results, idx);
  } catch (e) { toast(e.message, 'err'); }
}
async function peAfterChange() {
  pe.namesLoaded = false;
  try { pe.status = await api('people_status'); peShowStatus(pe.status); } catch (e) {}
}
// A button that asks first: the first click arms it (red, 8 seconds), the second does it.
function peArm(btn, armedText, fn) {
  const label = btn.textContent;
  let timer = null;
  btn.addEventListener('click', async () => {
    if (!btn.classList.contains('confirm-armed')) {
      btn.classList.add('confirm-armed');
      btn.textContent = armedText;
      timer = setTimeout(() => { btn.classList.remove('confirm-armed'); btn.textContent = label; }, 8000);
      return;
    }
    clearTimeout(timer);
    btn.classList.remove('confirm-armed');
    btn.textContent = label;
    await fn();
  });
}

async function peRenderGroups() {
  const b = $('#peBody');
  b.innerHTML = '<p class="pe-n">Grouping faces that look alike…</p>';
  let g;
  try { [g] = await Promise.all([api('people_groups'), peLoadNames(true)]); }
  catch (e) { b.innerHTML = `<p class="pe-err">${peEsc(e.message)}</p>`; return; }
  if (!g.groups.length) {
    b.innerHTML = `<div class="cu-empty">${peScanning(pe.status) ? 'Faces are being found; the groups appear as it goes. <button type="button" id="peRegroup">Show groups now</button>'
      : pe.status.faces ? 'No groups of unnamed faces left. Each person\'s page (the People tab) suggests the faces that look like them.' : 'No faces found yet.'}</div>`;
    const rb = $('#peRegroup');
    if (rb) rb.addEventListener('click', peRenderGroups);
    return;
  }
  b.innerHTML = `<p class="pe-hint">Faces that look like one person, the largest groups first. Untick any face that is not them, then type who it is (or pick a name), or choose Ignore for people you do not need named. <button type="button" id="peRegroup">Group again</button></p>`;
  $('#peRegroup').addEventListener('click', peRenderGroups);
  g.groups.forEach((grp, gi) => {
    const sec = document.createElement('section');
    sec.className = 'pe-group';
    sec.setAttribute('aria-label', `Group ${gi + 1}: ${pePlural(grp.size, 'face', 'faces')}`);
    const faces = document.createElement('div');
    faces.className = 'pe-faces';
    grp.faces.forEach(f => faces.appendChild(peTile(f, true)));
    if (grp.size > grp.faces.length) faces.insertAdjacentHTML('beforeend', `<span class="pe-more">and ${grp.size - grp.faces.length} more, shown after you name these</span>`);
    const row = document.createElement('div');
    row.className = 'pe-row';
    row.innerHTML = `<label for="peName${gi}">Who is this?</label><input type="text" id="peName${gi}" list="pePeopleList" autocomplete="off"><button type="button" class="primary">Name them</button><button type="button">Ignore</button><span class="pe-err" role="status"></span>`;
    const [nameBtn, ignBtn] = row.querySelectorAll('button');
    const input = row.querySelector('input');
    const msg = row.querySelector('.pe-err');
    const count = () => {
      const n = peTicked(faces).length;
      nameBtn.textContent = n === grp.faces.length ? `Name them (${n})` : `Name the ticked (${n})`;
      ignBtn.textContent = `Ignore (${n})`;
      nameBtn.disabled = ignBtn.disabled = !n;
    };
    faces.addEventListener('change', count);
    count();
    const name = async () => {
      const ids = peTicked(faces), not = peTicked(faces, false), who = input.value.trim();
      if (!ids.length) return;
      if (!who) { msg.textContent = 'Type a name first.'; input.focus(); return; }
      nameBtn.disabled = true;
      try {
        const r = await api('people_assign', { body: { faces: ids, name: who } });
        if (not.length) await api('people_reject', { body: { faces: not, person: r.person.id } });
        toast(`${pePlural(ids.length, 'face', 'faces')} named ${r.person.name}.`, 'ok');
        sec.remove();
        peAfterChange();
      } catch (e) { msg.textContent = e.message; nameBtn.disabled = false; }
    };
    nameBtn.addEventListener('click', name);
    input.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); name(); } });
    ignBtn.addEventListener('click', async () => {
      const ids = peTicked(faces);
      if (!ids.length) return;
      try { await api('people_ignore', { body: { faces: ids } }); sec.remove(); peAfterChange(); }
      catch (e) { msg.textContent = e.message; }
    });
    sec.appendChild(faces);
    sec.appendChild(row);
    b.appendChild(sec);
  });
  if (g.total > g.groups.length) b.insertAdjacentHTML('beforeend', `<p class="pe-n">${pePlural(g.total - g.groups.length, 'more group follows', 'more groups follow')} as you name these (Group again).</p>`);
}

async function peRenderPeople() {
  const b = $('#peBody');
  let list;
  try { list = await peLoadNames(true); } catch (e) { b.innerHTML = `<p class="pe-err">${peEsc(e.message)}</p>`; return; }
  if (!list.length) { b.innerHTML = '<div class="cu-empty">Nobody is named yet. Name the groups under "Who is this?".</div>'; return; }
  b.innerHTML = '<p class="pe-hint">Everyone you have named, most photos first. Open someone to confirm the faces that look like them.</p><div class="pe-people"></div>';
  const grid = b.querySelector('.pe-people');
  list.forEach(p => {
    const c = document.createElement('button');
    c.type = 'button';
    c.className = 'pe-card';
    c.innerHTML = `${p.cover ? `<img alt="" src="${peFaceUrl(p.cover)}">` : '<span class="pe-noface"></span>'}<span class="pe-name">${peEsc(p.name)}</span><span class="pe-n">${pePlural(p.photos, 'photo', 'photos')}</span>`;
    c.addEventListener('click', () => { pe.personId = p.id; pe.page = 0; peRender(); });
    grid.appendChild(c);
  });
}

async function peRenderPerson(id) {
  const b = $('#peBody');
  b.innerHTML = '<p class="pe-n">Looking for faces like theirs…</p>';
  let r;
  try { [r] = await Promise.all([api('people_person', { qs: 'id=' + id + '&page=' + pe.page }), peLoadNames()]); }
  catch (e) { b.innerHTML = `<p class="pe-err">${peEsc(e.message)}</p>`; return; }
  const p = r.person, nm = peEsc(p.name);
  const pages = Math.ceil(p.faces / r.per);
  b.innerHTML = `<div class="pe-head">
      <button type="button" id="peBack">‹ Everyone</button>
      ${p.cover ? `<img alt="" src="${peFaceUrl(p.cover)}">` : ''}
      <h3>${nm}</h3><span class="pe-n">${pePlural(p.photos, 'photo', 'photos')}</span>
      <button type="button" id="pePhotosBtn">Show their photos</button>
      <input type="text" id="peRenameIn" list="pePeopleList" autocomplete="off" aria-label="Name" value="${nm}"><button type="button" id="peRenameBtn">Rename</button>
      <button type="button" id="peRemoveBtn">Remove from the list</button>
    </div>
    <p class="pe-hint">Renaming to the name of someone already in the list joins the two. Removing someone leaves their faces unnamed.</p>
    <h4 class="pe-sec">Is this ${nm}? <span class="pe-n">${r.suggestions.length ? pePlural(r.suggestions.length, 'face looks', 'faces look') + ' like them' : 'No more faces look like them.'}</span></h4>
    <div class="pe-faces" id="peSug"></div>
    <div class="pe-row" id="peSugRow"><button type="button" class="primary" id="peSaveBtn"></button><span class="pe-n">Ticked: ${nm}. Unticked: not ${nm} (not suggested again). The ones ticked for you look most like them.</span><span class="pe-err" id="peSugMsg" role="status"></span></div>
    <h4 class="pe-sec">${nm} <span class="pe-n">${pePlural(p.faces, 'face', 'faces')}${pages > 1 ? `, page ${pe.page + 1} of ${pages}` : ''}</span></h4>
    <div class="pe-faces" id="peConf"></div>
    <div class="pe-row"><button type="button" id="peUnBtn" disabled>Not ${nm}: take off the ticked</button>${pe.page > 0 ? '<button type="button" id="pePrev">‹ Newer</button>' : ''}${pe.page + 1 < pages ? '<button type="button" id="peNext">Older ›</button>' : ''}<span class="pe-err" id="peConfMsg" role="status"></span></div>`;
  $('#peBack').addEventListener('click', () => { pe.personId = null; peRender(); });
  $('#pePhotosBtn').addEventListener('click', () => { $('#q').value = '"' + p.name + '"'; $('#peopleDlg').close(); doSearch(); });
  const sug = $('#peSug'), conf = $('#peConf');
  r.suggestions.forEach(f => sug.appendChild(peTile(f, f.tick)));
  r.confirmed.forEach(f => conf.appendChild(peTile(f, false)));
  $('#peSugRow').hidden = !r.suggestions.length;
  const saveBtn = $('#peSaveBtn'), unBtn = $('#peUnBtn');
  const counts = () => {
    const yes = peTicked(sug).length, no = peTicked(sug, false).length;
    saveBtn.textContent = `Save: ${yes} ${yes === 1 ? 'is' : 'are'} ${p.name}, ${no} ${no === 1 ? 'is' : 'are'} not`;
    const un = peTicked(conf).length;
    unBtn.disabled = !un;
    unBtn.textContent = `Not ${p.name}: take off the ticked (${un})`;
  };
  sug.addEventListener('change', counts);
  conf.addEventListener('change', counts);
  counts();
  saveBtn.addEventListener('click', async () => {
    const yes = peTicked(sug), no = peTicked(sug, false);
    saveBtn.disabled = true;
    try {
      if (yes.length) await api('people_assign', { body: { faces: yes, person: p.id } });
      if (no.length) await api('people_reject', { body: { faces: no, person: p.id } });
      toast(`${pePlural(yes.length, 'face', 'faces')} confirmed as ${p.name}.`, 'ok');
      await peAfterChange();
      peRenderPerson(id);   // with more confirmed, more look like them
    } catch (e) { $('#peSugMsg').textContent = e.message; saveBtn.disabled = false; }
  });
  unBtn.addEventListener('click', async () => {
    try { await api('people_unassign', { body: { faces: peTicked(conf) } }); await peAfterChange(); peRenderPerson(id); }
    catch (e) { $('#peConfMsg').textContent = e.message; }
  });
  const rename = async () => {
    const name = $('#peRenameIn').value.trim();
    if (!name || name === p.name) return;
    try { const r2 = await api('people_rename', { body: { person: p.id, name } }); pe.personId = r2.person.id; await peAfterChange(); peRenderPerson(r2.person.id); }
    catch (e) { $('#peConfMsg').textContent = e.message; }
  };
  $('#peRenameBtn').addEventListener('click', rename);
  $('#peRenameIn').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); rename(); } });
  peArm($('#peRemoveBtn'), `Click again to remove ${p.name}`, async () => {
    try { await api('people_delete', { body: { person: p.id } }); pe.personId = null; await peAfterChange(); peRender(); }
    catch (e) { $('#peConfMsg').textContent = e.message; }
  });
  const prev = $('#pePrev'), next = $('#peNext');
  if (prev) prev.addEventListener('click', () => { pe.page--; peRenderPerson(id); });
  if (next) next.addEventListener('click', () => { pe.page++; peRenderPerson(id); });
}

$('#peopleBtn').addEventListener('click', peOpen);
$('#peClose').addEventListener('click', () => $('#peopleDlg').close());
$('#peopleDlg').addEventListener('close', () => { clearTimeout(pe.timer); pe.timer = null; });
document.querySelectorAll('[data-pe-tab]').forEach(t => t.addEventListener('click', () => { pe.tab = t.dataset.peTab; pe.personId = null; peRender(); }));
$('#peScanBtn').addEventListener('click', async () => {
  try { pe.status = await api('people_scan', { body: {} }); peShowStatus(pe.status); peSchedule(); } catch (e) { toast(e.message, 'err'); }
});
$('#peStopBtn').addEventListener('click', async () => { try { await api('people_scan_cancel', { body: {} }); } catch (e) {} });
peArm($('#peForgetBtn'), 'Click again: forget every face and name', async () => {
  try { pe.status = await api('people_forget', { body: {} }); pe.personId = null; pe.namesLoaded = false; peShowStatus(pe.status); peRender(); toast('Every face and name is forgotten.', 'ok'); }
  catch (e) { toast(e.message, 'err'); }
});

// ---- The photo view's faces (F): a box round each face, its name under it; click to name it ----
const lbf = { on: prefs.get('pf.lbFaces') === '1', seq: 0, faces: [], scanned: false };
$('#lbFacesBtn').setAttribute('aria-pressed', String(lbf.on));
function lbFacesToggle() {
  lbf.on = !lbf.on;
  prefs.set('pf.lbFaces', lbf.on ? '1' : '0');
  $('#lbFacesBtn').setAttribute('aria-pressed', String(lbf.on));
  lbFacesLoad();
}
$('#lbFacesBtn').addEventListener('click', lbFacesToggle);
async function lbFacesLoad() {
  const seq = ++lbf.seq;
  lbFacePopClose();
  lbf.faces = [];
  const r = lastResults[lbIndex];
  if (!lbf.on || !r || isVideoRow(r)) { $('#lbFaceLayer').hidden = true; return; }
  try {
    const d = await api('people_photo', { qs: 'id=' + encodeURIComponent(r.id) });
    if (seq !== lbf.seq) return;
    lbf.faces = d.faces;
    lbf.scanned = d.scanned;
  } catch (e) { return; }
  lbFacesDraw();
}
function lbFacesDraw() {
  const layer = $('#lbFaceLayer'), img = $('#lbImg');
  layer.innerHTML = '';
  if (!lbf.on || !$('#lightbox').open || img.classList.contains('lb-pending') || !img.naturalWidth) { layer.hidden = true; return; }
  const dr = $('#lightbox').getBoundingClientRect(), ir = img.getBoundingClientRect();
  Object.assign(layer.style, { left: (ir.left - dr.left) + 'px', top: (ir.top - dr.top) + 'px', width: ir.width + 'px', height: ir.height + 'px' });
  layer.hidden = false;
  if (!lbf.faces.length) {
    layer.innerHTML = `<span class="lb-face-none">${lbf.scanned ? 'No faces found in this photo.' : 'Faces not found yet: open People to find them.'}</span>`;
    lbFaceNotePlace();
    return;
  }
  lbf.faces.forEach(f => {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'lb-face' + (f.name ? ' named' : '') + (f.ignored ? ' ignored' : '');
    const [x, y, w, h] = f.box;
    Object.assign(b.style, { left: (x * 100) + '%', top: (y * 100) + '%', width: (w * 100) + '%', height: (h * 100) + '%' });
    b.setAttribute('aria-label', f.name ? 'Face: ' + f.name : 'Face not named; click to name it');
    b.innerHTML = `<span>${peEsc(f.name || (f.ignored ? 'ignored' : 'Who?'))}</span>`;
    b.addEventListener('click', e => { e.stopPropagation(); lbFacePop(f, b); });
    layer.appendChild(b);
  });
}
// The "no faces" note: at the top of the photo, but below the buttons (which can take several rows).
function lbFaceNotePlace() {
  const note = document.querySelector('#lbFaceLayer .lb-face-none');
  if (!note || !$('#lightbox').open) return;
  const under = document.querySelector('#lightbox .lb-tools').getBoundingClientRect().bottom + 10;
  note.style.top = Math.max(12, under - $('#lbFaceLayer').getBoundingClientRect().top) + 'px';
}
new ResizeObserver(lbFaceNotePlace).observe(document.querySelector('#lightbox .lb-tools'));
$('#lbImg').addEventListener('load', lbFacesDraw);
window.addEventListener('resize', () => { if (lbf.on && $('#lightbox').open) lbFacesDraw(); });
function lbFacePopClose() { const p = $('#lbFacePop'); if (p) p.remove(); }
async function lbFacePop(f, anchor) {
  lbFacePopClose();
  try { await peLoadNames(); } catch (e) {}
  const pop = document.createElement('div');
  pop.id = 'lbFacePop';
  pop.className = 'lb-face-pop';
  pop.setAttribute('role', 'dialog');
  pop.setAttribute('aria-label', 'Who is this?');
  pop.innerHTML = `<img alt="" src="${peFaceUrl(f.id)}"><div style="flex:1;min-width:0">
      <label for="lbFaceName">Who is this?</label>
      <input type="text" id="lbFaceName" list="pePeopleList" autocomplete="off" value="${peEsc(f.name || '')}">
      <div class="lb-face-who" id="lbFaceWho"></div>
      <div class="pe-row"><button type="button" class="primary" id="lbFaceSave">Save</button>${f.name ? `<button type="button" id="lbFaceClear">Not ${peEsc(f.name)}</button>` : ''}<button type="button" id="lbFaceIgnore">${f.ignored ? 'Stop ignoring' : 'Ignore'}</button></div>
      <p class="pe-err" id="lbFaceMsg" role="status"></p></div>`;
  pop.addEventListener('click', e => e.stopPropagation());
  $('#lightbox').appendChild(pop);
  const dr = $('#lightbox').getBoundingClientRect(), ar = anchor.getBoundingClientRect();
  const left = Math.min(Math.max(8, ar.left - dr.left), dr.width - pop.offsetWidth - 8);
  const below = ar.bottom - dr.top + 28;
  const top = below + pop.offsetHeight > dr.height - 8 ? Math.max(8, ar.top - dr.top - pop.offsetHeight - 8) : below;
  Object.assign(pop.style, { left: left + 'px', top: top + 'px' });
  const input = $('#lbFaceName'), msg = $('#lbFaceMsg');
  input.focus();
  const done = async () => {
    lbFacePopClose();
    pe.namesLoaded = false;
    const r = lastResults[lbIndex];
    try {
      const row = await api('image_info', { qs: 'id=' + encodeURIComponent(r.id) });
      r.faces = row.faces;
      $('#lbFaces').textContent = r.faces ? '👤 people: ' + r.faces : '';
    } catch (e) {}
    lbFacesLoad();
  };
  const save = async () => {
    const name = input.value.trim();
    if (!name) { msg.textContent = 'Type a name.'; return; }
    try { await api('people_assign', { body: { faces: [f.id], name } }); await done(); } catch (e) { msg.textContent = e.message; }
  };
  $('#lbFaceSave').addEventListener('click', save);
  input.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); save(); } });
  const clear = $('#lbFaceClear');
  if (clear) clear.addEventListener('click', async () => { try { await api('people_unassign', { body: { faces: [f.id] } }); await done(); } catch (e) { msg.textContent = e.message; } });
  $('#lbFaceIgnore').addEventListener('click', async () => { try { await api('people_ignore', { body: { faces: [f.id], ignored: !f.ignored } }); await done(); } catch (e) { msg.textContent = e.message; } });
  if (!f.name && !f.ignored) {
    api('people_who', { qs: 'face=' + f.id }).then(r => {
      const w = $('#lbFaceWho');
      if (!w) return;
      const likely = r.who.filter(x => x.likely).slice(0, 3);
      if (!likely.length) return;
      w.textContent = 'Looks like:';
      likely.forEach(x => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = x.person.name;
        btn.addEventListener('click', () => { input.value = x.person.name; save(); });
        w.appendChild(btn);
      });
    }).catch(() => {});
  }
}
$('#selShareBtn').addEventListener('click', () => {
  const ids = [...selectedIds];
  const rows = new Map(lastResults.map(r => [r.id, r]));
  shOpen(ids, ids.map(id => rows.get(id)).filter(Boolean));
});
$('#bCancel').addEventListener('click', () => $('#batchDlg').close());
$('#batchDlg').addEventListener('keydown', e => e.stopPropagation());
$('#bStart').addEventListener('click', async () => {
  const steps = [['#bDeblur', 'deblur'], ['#bColor', 'color'], ['#bEnlarge', 'enlarge']].filter(([s]) => $(s).checked).map(([, k]) => k);
  $('#bStart').disabled = true;
  $('#bStatus').textContent = '';
  try {
    await api('batch_start', { body: { ids: bSelected().ids, steps, ai: $('#bAi').checked && !$('#bAi').disabled, engine: bEngine(),
      auto: $('#bAuto').checked && !$('#bAuto').disabled && $('#bAi').checked, fal: bFal() } });
    $('#batchDlg').close();
    qOpen();
  } catch (e) {
    $('#bStatus').textContent = e.message;
    $('#bStart').disabled = false;
  }
});

// ---- Rotate and Flip (lib/Rotate.php): a quarter turn, or left to right; lossless (only the EXIF
// Orientation tag changes). dir: 'cw', 'ccw' or 'flip'.
let lbRotating = false;
async function lbRotate(dir) {
  if (lbIndex < 0 || lbRotating || !lastResults[lbIndex]) return;
  const r = lastResults[lbIndex];
  const flip = dir === 'flip';
  if (!/\.jpe?g$/i.test(r.path || '')) { toast((flip ? 'Flipping' : 'Rotating') + ' works for JPEG photos only.', 'err', 4000); return; }
  lbRotating = true;
  $('#lbRotL').disabled = $('#lbRotR').disabled = $('#lbFlipBtn').disabled = true;
  try {
    const res = flip ? await api('flip', { body: { id: r.id } }) : await api('rotate', { body: { id: r.id, dir } });
    const row = Object.assign({}, r, res.image);
    lastResults[lbIndex] = row;
    lbShowImage(row);
    lbLoadDetails(row);   // its size as shown and its rotation changed
    const img = document.querySelector('.card[data-id="' + r.id + '"] .imgwrap img');
    if (img) img.src = 'thumb.php?id=' + encodeURIComponent(r.id) + '&v=' + row.v;
  } catch (e) {
    toast(e.message, 'err', 5000);
  } finally {
    lbRotating = false;
    $('#lbRotL').disabled = $('#lbRotR').disabled = $('#lbFlipBtn').disabled = false;
  }
}
$('#lbRotL').addEventListener('click', e => { e.stopPropagation(); lbRotate('ccw'); });
$('#lbRotR').addEventListener('click', e => { e.stopPropagation(); lbRotate('cw'); });
$('#lbFlipBtn').addEventListener('click', e => { e.stopPropagation(); lbRotate('flip'); });

$('#lbFixBtn').addEventListener('click', e => {
  e.stopPropagation();
  if (lbIndex >= 0 && lastResults[lbIndex]) dbOpen(lastResults[lbIndex]);
});
$('#lbEnlBtn').addEventListener('click', e => {
  e.stopPropagation();
  if (lbIndex >= 0 && lastResults[lbIndex]) dbOpen(lastResults[lbIndex], 'enlarge');
});

$('#cleanupBtn').addEventListener('click', cuOpen);
$('#cuClose').addEventListener('click', () => $('#cleanupDlg').close());
$('#cleanupDlg').addEventListener('close', () => { cu.stop = true; cuDisarm(); });
$('#cuAnalyzeBtn').addEventListener('click', cuAnalyze);
$('#cuStopBtn').addEventListener('click', () => { cu.stop = true; $('#cuProgTxt').textContent = 'Stopping after this batch…'; });
$$('#cleanupDlg [data-cu-tab]').forEach(b => {
  b.addEventListener('click', () => cuSwitchTab(b.dataset.cuTab));
  b.addEventListener('keydown', e => {
    if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
    e.preventDefault();
    const i = CU_TABS.indexOf(cu.tab) + (e.key === 'ArrowRight' ? 1 : -1);
    cuSwitchTab(CU_TABS[(i + CU_TABS.length) % CU_TABS.length], true);
  });
});
$('#cuBlurRange').addEventListener('input', () => { cu.page.blurry = 0; cuFilter('blurry'); cuDisarm(); cuRender(); });
$('#cuBlurAi').addEventListener('change', () => { cu.page.blurry = 0; cuFilter('blurry'); cuDisarm(); cuRender(); });
$('#cuSmallSide').addEventListener('change', () => { cu.page.small = 0; cuFilter('small'); cuDisarm(); cuRender(); });
$('#cuDupMode').addEventListener('change', async () => {
  cu.page.duplicates = 0;
  $('#cuBody').innerHTML = '<div class="cu-empty">Looking for duplicates…</div>';
  try { await cuLoad('duplicates'); } catch (e) { toast(e.message, 'err'); }
  cuDisarm();
  cuRender();
});
$('#cuSelAll').addEventListener('click', () => cuSelectIds(cu.tab === 'duplicates' ? cuSelectable('all') : cuIds(cu.tab)));
$('#cuSelNone').addEventListener('click', () => cuSelectIds([]));
// Versions & originals: every kept original back in its photo's place at once.
async function cuRestoreCount() {
  const b = $('#cuRestoreAllBtn');
  try {
    const r = await api('restore_list');
    b.dataset.n = r.photos.length;
    b.hidden = !r.photos.length;
    b.textContent = `Restore every original (${r.photos.length.toLocaleString()})`;
  } catch (e) { b.hidden = true; }
}
$('#cuRestoreAllBtn').addEventListener('click', () => {
  const b = $('#cuRestoreAllBtn'), n = +(b.dataset.n || 0);
  armedClick(b, `Click again: put ${n.toLocaleString()} originals back`, async () => {
    b.disabled = true;
    try {
      const r = await api('restore_many', { body: {} });
      if (r.stats) setStats(r.stats);
      toast(`Restored ${r.restored.length.toLocaleString()} ${r.restored.length === 1 ? 'original' : 'originals'}; the versions that had replaced them are kept next to them.`
        + (r.failed.length ? ` ${r.failed.length} could not be: ${r.failed[0].name}: ${r.failed[0].error}` : ''), r.failed.length ? 'err' : 'ok', 8000);
      await cuLoad('originals');
      cuRender();
      doSearch();
    } catch (e) { toast(e.message, 'err'); }
    b.disabled = false;
    cuRestoreCount();
  });
});
// Invert: of what Select all would select (for duplicates, everything but the best copies), the
// unselected become the selection.
$('#cuSelInvert').addEventListener('click', () => {
  const cur = cu.sel[cu.tab];
  cuSelectIds((cu.tab === 'duplicates' ? cuSelectable('all') : cuIds(cu.tab)).filter(id => !cur.has(id)));
});
$('#cuSelExtra').addEventListener('click', () => cuSelectIds(cuSelectable('extra')));
$('#cuKeepBtn').addEventListener('click', cuKeep);
$('#cuDeleteBtn').addEventListener('click', () => {
  if (!cu.sel[cu.tab].size || cu.busy) return;
  if ($('#cuDeleteBtn').classList.contains('armed')) cuDelete(); else cuArm();
});
$('#cuDeleteCancel').addEventListener('click', cuDisarm);
$('#cuPrev').addEventListener('click', () => { cu.page[cu.tab]--; cuRender(); $('#cuBody').scrollTop = 0; });
$('#cuNext').addEventListener('click', () => { cu.page[cu.tab]++; cuRender(); $('#cuBody').scrollTop = 0; });
$('#cuUnkeepBtn').addEventListener('click', async () => {
  const b = $('#cuUnkeepBtn');
  if (!cu.unkeepArmed) {
    cu.unkeepArmed = true;
    b.textContent = 'Click again to show them again';
    setTimeout(() => { cu.unkeepArmed = false; b.textContent = 'Show kept photos again'; }, 8000);
    return;
  }
  cu.unkeepArmed = false;
  b.textContent = 'Show kept photos again';
  try {
    const r = await api('cleanup_unkeep_all', { body: {} });
    if (r.status) cuSetStatus(r.status);
    toast(`${cuPlural(r.changed, 'photo')} will be suggested again`);
    await cuLoadAll();
  } catch (e) { toast(e.message, 'err'); }
});
// A link to index.php#cleanup (or #cleanup-duplicates etc.) opens the review screen.
if (/^#cleanup\b/.test(location.hash)) {
  const t = location.hash.split('-')[1];
  if (CU_TABS.includes(t)) cuSwitchTab(t);
  cuOpen();
}
// ---- end Clean up ----
</script>
</body>
</html>
