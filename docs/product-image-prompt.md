# Product image prompt — one image that survives every crop

Each project carries **one** product image. The tracker cuts it into five sizes
(`config/project-images.php`), and each cut keeps a different part of the
picture. This page explains where the safe area is and gives a prompt to paste
into an AI image tool so the image works in all five.

## The five cuts

| Size | Shape | Used on | What it keeps from a square image |
|---|---|---|---|
| `square` 1200×1200 | 1:1 | hello featured tile, Quick Cards | **everything** |
| `portrait` 900×1200 | 3:4 | hello book & game cards | full height, **middle 75% of the width** |
| `poster` 1200×1500 | 4:5 | `/puzzles` shelf card | full height, **middle 80% of the width** |
| `share` 1200×630 | 1.91:1 | social share previews | full width, **top 52% of the height** |
| `vault` 1520×760 | 2:1 | Puzzle Vault header banner | full width, **top 50% of the height** |

Every cut fills its whole frame and never adds bars. The tall cuts trim the
sides evenly. The two wide cuts keep the **top** of the image, because that is
where a title sits.

## The safe zone

Start from a **square** image. It is the shape the hello tile uses without
cropping, and it leaves the largest area that appears in all five cuts:

```
 0%      12.5%                         87.5%     100%
 ┌────────┬──────────────────────────────┬────────┐  0%
 │        │                              │        │
 │  side  │   SAFE ZONE — in every cut   │  side  │
 │ margin │   title, product name, the   │ margin │
 │        │   main subject's face/focus  │        │
 ├────────┼──────────────────────────────┼────────┤ 50%
 │        │                              │        │
 │  side  │  LOWER HALF — square, poster │  side  │
 │ margin │  and portrait only. Nice to  │ margin │
 │        │  have, never needed.         │        │
 └────────┴──────────────────────────────┴────────┘ 100%
```

- **Must stay in the safe zone:** the title, any words at all, faces, and the
  one object that says what the product is. Keep a little air inside it too:
  roughly **16%–84% across and 4%–46% down**.
- **Side margins:** background that simply continues (texture, pattern,
  scenery). They show only in the square and in the wide cuts.
- **Lower half:** supporting art that finishes the square — props, a table
  surface, a scene continuing. The wide cuts drop it entirely, so the top half
  has to read as a complete picture on its own.

## The prompt

Replace the `[BRACKETS]`. For the style line, paste the colours, fonts and
mood from the product's `STYLING.md`.

```text
Create a square (1:1) product image, as large as you can make it (at least
2400 x 2400 pixels), for a digital product called "[PRODUCT NAME]" — a
[PRODUCT TYPE, e.g. printable elimination puzzle / murder mystery party game /
printable habit tracker].

Style: [PASTE FROM STYLING.md — colours, fonts, theme, mood].

This image will be automatically cropped to several shapes: a tall 3:4 cut
that keeps only the middle 75% of the width, a 4:5 cut that keeps the middle
80%, and two wide banners (1.91:1 and 2:1) that keep only the TOP HALF of the
image. It must look finished and intentional in every one of them. Compose it
like this:

1. Put the title "[TITLE TEXT]" and the main subject ([DESCRIBE THE HERO
   SUBJECT]) entirely inside the upper-middle area: between 16% and 84% of the
   width, and between 4% and 46% of the height. Nothing important may touch or
   cross those lines. Keep the title large, bold and readable at small sizes.
2. Make the top half a complete, balanced composition on its own. It will be
   used alone as a wide banner.
3. Fill the lower half with supporting, decorative content ([e.g. scattered
   clue cards, props, a textured tabletop]) that completes the square but
   holds no text, no faces and nothing essential. It will be cut off in the
   banners.
4. Let the background run all the way to every edge with no borders, frames,
   vignettes or corner decorations. The left and right 12% are trimmed in the
   tall cuts, so they must be plain continuation of the background.
5. The only words in the image are the title[, and "[SUBTITLE]"]. No other
   lettering, no watermark, no signature, no fake logos, no mock UI.
```

## After uploading

Open the project's **Product Image** panel on the form and look at every size.
If one cut still clips something, upload a hand-made crop for **that size
only**. The others, and the stored original, are left alone. Typical cases are
the Poster cut for the `/puzzles` shelf and the Vault banner.

The vault banner is sent when the puzzle is created in or linked to the vault
(`pushPuzzleBanner()` in `lib/puzzle-vault.php`). **Replacing the image
afterwards does not resend it**: upload the new banner in the Puzzles admin.

Uploads can be JPG, PNG, WEBP or GIF, up to 15 MB and 5000 × 8000 pixels.

**If the sizes change,** the percentages on this page come from
`PROJECT_IMAGE_VARIANTS` in `config/project-images.php`. Recompute them when a
size is added or reshaped.
