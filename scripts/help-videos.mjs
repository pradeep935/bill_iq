// Lists every guide (screen guides and step-by-step examples) so a video can be made for each,
// writes docs/help-videos.md (what to record) and adds any new guide to public/help-videos.json (where the YouTube links go).
// Run:  node scripts/help-videos.mjs      Links already in the JSON file are never touched.
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { guideTopics, pageHelp, startGuide } from '../resources/js/Components/Help/pageHelp.js';
import { howTo } from '../resources/js/Components/Help/howTo.js';

const jsonPath = new URL('../public/help-videos.json', import.meta.url);
const docPath = new URL('../docs/help-videos.md', import.meta.url);
const current = existsSync(jsonPath) ? JSON.parse(readFileSync(jsonPath, 'utf8')) : {};
const videos = { ...(current.videos || {}) };
const lines = ['# Help videos: what to record', '', 'One short video (1–3 minutes) for each guide. Upload to YouTube, then paste the link in `public/help-videos.json` next to the same key. No rebuild is needed: save, commit, push, `git pull` on the server.', '', 'Tip: record the screen with your voice, in the same order as the steps below.', ''];
const want = [];
guideTopics.forEach(([name, key]) => { const guide = key === 'getting-started' ? startGuide : pageHelp[key]; if (guide) want.push({ key, title: name, steps: guide.steps || [], intro: guide.what }); });
const listed = new Set(want.map((row) => row.key));
Object.keys(pageHelp).filter((key) => !listed.has(key)).forEach((key) => want.push({ key, title: key.replace('|', ' – '), steps: pageHelp[key].steps || [], intro: pageHelp[key].what }));
howTo.forEach((item) => want.push({ key: `how:${item.id}`, title: `How to: ${item.title}`, steps: item.steps || [], intro: item.intro || '' }));
let added = 0;
want.forEach(({ key, title, steps, intro }) => {
    if (!(key in videos)) { videos[key] = ''; added += 1; }
    lines.push(`## ${title}`, `Key: \`${key}\``, '', intro ? `${intro}` : '', '');
    steps.forEach((step, index) => lines.push(`${index + 1}. ${step}`));
    lines.push('', `YouTube link: ${videos[key] || '_not made yet_'}`, '');
});
const ordered = Object.fromEntries(want.map(({ key }) => [key, videos[key] || '']));
Object.keys(videos).forEach((key) => { if (!(key in ordered)) ordered[key] = videos[key]; });
writeFileSync(jsonPath, JSON.stringify({ _readme: 'Paste the YouTube link of each guide video after its key, between the quotes. Empty = no video button. Save, commit, push, git pull. No build needed.', videos: ordered }, null, 2) + '\n');
mkdirSync(new URL('../docs/', import.meta.url), { recursive: true });
writeFileSync(docPath, lines.join('\n') + '\n');
console.log(`${want.length} guides, ${added} new, ${Object.values(ordered).filter(Boolean).length} with a video`);
