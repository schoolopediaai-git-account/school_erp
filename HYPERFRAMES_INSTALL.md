# HyperFrames — install plan (nothing installed yet)

Source: https://github.com/heygen-com/hyperframes (read on 2026-09-25)

## What it is

An open-source framework from HeyGen that turns **HTML + CSS + media + animations into MP4 videos**.
You write a plain `index.html` (with `data-start`, `data-duration` attributes for timing and GSAP/CSS
for animation) and HyperFrames renders it frame by frame with Puppeteer + FFmpeg.

- Built for AI coding agents (Claude Code etc.): it ships "skills" such as `/product-launch-video`,
  `/pr-to-video`, `/slideshow`, `/motion-graphics`, `/embedded-captions`.
- License: **Apache 2.0** — free, no per-render fee, commercial use allowed.
- Not related to the School ERP code. It would be a separate tool.

## Prerequisites — checked on this machine

| Needed | Required | This PC | Status |
|---|---|---|---|
| Node.js | 22+ | v22.17.0 | OK |
| npm / npx | any | 10.9.2 | OK |
| FFmpeg | any | was a broken link; reinstalled 9.0.2 via `winget install --id Gyan.FFmpeg -e` | OK |
| Git LFS | only to clone the repo for development | installed | OK |

Nothing extra has to be installed first.

## Install options (pick one)

### Option A — as Claude Code skills (recommended if you want Claude to make videos)

```bash
npx skills add heygen-com/hyperframes
```

- Opens an interactive picker; "Core Skills" are selected by default.
- All 21 skills: `npx skills add heygen-com/hyperframes --all`
- One skill only: `npx skills add heygen-com/hyperframes --skill <name>`
- Later updates (non-interactive): `npx hyperframes skills update`

What this changes: adds skill files to the Claude Code skills folder (user or project level,
depending on what you choose in the picker). If added at project level inside `school_erp`,
they would show up in the repo — better to install at user level or in a separate folder.

### Option B — plain CLI, a separate video project

Run this **outside** the school_erp repo, e.g. in `E:\others\sbm\videos`:

```bash
npx hyperframes init my-video
cd my-video
npx hyperframes preview   # opens a browser preview with live reload
npx hyperframes render    # writes an MP4
```

What this changes: creates a new `my-video` folder and downloads the `hyperframes` npm package
(which pulls in Puppeteer + a headless Chromium, a few hundred MB).

### Option C — clone the source (only to contribute to HyperFrames itself)

```bash
git lfs install
git clone https://github.com/heygen-com/hyperframes.git
```

~240 MB of test videos via LFS. Not needed just to use it.

## Other CLI commands (for reference)

| Command | Purpose |
|---|---|
| `npx hyperframes lint` / `check` | validate a composition |
| `npx hyperframes snapshot` | still frame |
| `npx hyperframes doctor` | check the environment |
| `npx hyperframes add <block>` / `catalog` | install ready-made blocks |
| `npx hyperframes publish` | publish |
| `npx hyperframes cloud render` | render on HeyGen's cloud (sends your files to HeyGen) |
| `npx hyperframes lambda deploy/render/progress` | render on your own AWS Lambda |

## Things to know

- Local rendering is fully offline; only `cloud render` sends content to HeyGen.
- `npx` downloads and runs code from npm — normal for this kind of tool, but it is third-party code.
- Recommended: keep it out of the `school_erp` repo (this file included — delete it once decided).
