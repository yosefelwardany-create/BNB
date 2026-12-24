# Habitat brand

The final logo pack. The mark is a house that is also a robot: the guest agent
that lives in every property. It has a body with a visor cut out of it, two
eyes, two ears and an antenna.

![The logo pack at a glance](habitat-logo-overview.webp)

## Colours

| Name  | Hex       | Used for                                      |
|-------|-----------|-----------------------------------------------|
| Ink   | `#11160F` | The mark on light ground; app icon background |
| Cream | `#EEF0E4` | The mark and wordmark on dark ground          |
| Lime  | `#D4E157` | Eyes, ears and antenna on dark ground         |
| Olive | `#6F8F22` | Eyes, ears and antenna on light ground        |

In the app these are `--mark-ink`, `--mark-cream`, `--mark-lime` and
`--mark-olive` (`frontend/src/styles/tokens.css`). The interface keeps its own
palette (forest, lime, leaf). The mark is always drawn in these four colours,
so it matches the pack exactly.

## Files

- `svg/`: every variant from the pack.
  - `habitat-symbol-*`: the mark alone.
  - `habitat-logo-*`: the mark and the wordmark side by side.
  - `habitat-stacked-*`: the mark above the wordmark.
  - `habitat-app-icon-*`: the app icon on a dark or lime tile.
  - `favicon.svg`: the mark drawn larger on its tile, for small sizes.

  Each comes in `dark-bg`, `light-bg`, `lime-bg`, `black` and `white`.
- `habitat-logo-overview.webp`: the pack's overview sheet.

## Where it is used

- **The mark and wordmark in the app**: `frontend/src/components/BrandMark.tsx`
  draws them from the paths in `frontend/src/components/brandArt.ts`. These
  paths are copied from `svg/habitat-logo-dark-bg.svg`. The mark's parts are
  separate paths, so it can blink and its antenna can signal
  (`frontend/src/styles/future/brand.css`). Both stop for Calm motion
  (Settings > Display) and for anyone whose system asks for less motion.
- **The 3D bot**: `frontend/src/assets/brand/`.
  - `habitat-bot.webp` is the transparent render, trimmed and sized for the
    page.
  - `habitat-bot-blink.mp4` is the pack's blinking clip at 480px. Its dark
    background blends away on dark panels.
  - Both are drawn by `frontend/src/components/OrbitCore.tsx`, in the
    dashboard's hero (the still) and on the sign-in panel (the clip).
- **Favicons and home-screen icons**: `frontend/public/icons/`.
  - `favicon.svg`, `favicon-32.png` and `favicon-16.png` come from the pack
    as they are.
  - `apple-touch-icon.png` (180px), `icon-maskable-512.png`, `icon-192.png`
    and `icon-512.png` are rendered from `svg/habitat-app-icon-dark.svg`.
    The square ones are full bleed, because iOS and Android round the
    corners themselves; the other two keep the pack's rounded tile.
  - `public/favicon.ico` is the pack's, for pages outside the app.
