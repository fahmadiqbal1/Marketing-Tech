# Branded video templates (Remotion)

Server-side rendered branded videos. Invoked from PHP via
`App\Services\Media\MediaGenerationService::renderBrandedVideo($template, $props)`.

## Templates

| ID | Size | Duration | Purpose |
|----|------|----------|---------|
| `ClinicStatsCard` | 1080x1920 | 15s | Vertical post for IG Reels / TikTok / YT Shorts — animated logo intro, stats counters, Roman Urdu subtitle, CTA |

## Local dev

```bash
cd resources/remotion
npm install
npm start            # opens Remotion Studio at http://localhost:3000
```

## Manual render (CLI)

```bash
npx remotion render src/index.ts ClinicStatsCard out/test.mp4 \
  --props='{"businessName":"Aviva Healthcare","tagline":"...","stats":[...],...}'
```

## VPS render path

PHP calls `npx remotion render` via shell exec with props on stdin. Output goes
to `storage/app/temp/remotion-out/{uuid}.mp4`, then copied to MinIO under
`generated/videos/branded/{uuid}.mp4`. Standard worker timeout: 180s.

## Adding a new template

1. Create `src/MyTemplate.tsx` exporting a component + zod schema + defaults
2. Register it in `src/Root.tsx` with `<Composition id="MyTemplate" ... />`
3. The PHP side automatically can render it via `renderBrandedVideo('MyTemplate', $props)` — no PHP code changes needed
