# Product video

One MP4 per project, uploaded from the form's **Product Video** panel (under Product Image). It plays on:

- the project's card on **frenikadevon.com/puzzles**
- the featured tile on **hello.frenikadevon.com**, while the project is the featured product (pinned or automatic)
- a **giveaway page's prize section**, while the project is one of the prizes

Nothing has to be pressed per page. A product added to a giveaway later shows its video there straight away.

## How it works

The file lives only on frenikadevon, as `product-videos/<saved project slug>.mp4`. Each page asks for a video by the slug it already knows (`product_video_tag()` in that site's `lib/product-video.php`). There is no database column, feed field or catalog entry.

    browser (uploadProjectVideo() in js/project-form.js)
      -> api/project-video.php     one piece per request, nothing stored here
      -> product-video-api.php     on frenikadevon; token = FRENIKADEVON_LANDING_TOKEN

**Pieces** get past the host's upload limit and keep each PHP process short. The piece size is the smallest of 8 MB and both sites' PHP limits. A busy host is retried, and a resent piece overwrites itself. The old video stays live until the new one is whole and checked.

**Limits:** 100 MB (`PRODUCT_VIDEO_MAX_BYTES`), H.264 only. `product_video_problem()` reads the codec from the MP4's index and refuses HEVC (an iPhone's default), which shows a blank box in some browsers.

**On the pages:** tap to play, with the product image as the poster. `preload="none"` means nothing is fetched until someone presses play, so a page of cards adds no load to the shared host.

## Things to know

- **The release date holds back the card, not the file.** The pages only draw a video where the product is already showing, but the file's address can be guessed from the slug as soon as it is uploaded, like `giveaway-images/<slug>.jpg`.
- **Changing a project's slug loses track of its video.** The panel shows "No video yet" and the old file stays on frenikadevon until it is removed by hand. Upload again under the new slug.
- **The master stays in Dropbox.** This app keeps no copy, and uploads are not copied to Dropbox the way product images are. Anything that replaces frenikadevon's folder on the host must leave `product-videos/` alone, or the videos need uploading again.
- **`FRENIKADEVON_VIDEO_API`** in `config/integrations.php` is optional. The endpoint falls back to `https://frenikadevon.com/product-video-api.php`.
