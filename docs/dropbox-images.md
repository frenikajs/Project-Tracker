# Product images → the project's Dropbox folder

When a product image is uploaded on the project form, the server cuts it to every size (`config/project-images.php`). The form then calls `api/dropbox-images.php`, which saves the files into an **`Images`** folder inside the folder named in the project's **Dropbox** field. The `Images` folder is created if it isn't there yet.

| Upload | Saved to `<Dropbox folder>/Images/` |
|---|---|
| A new image | `<slug>-original.<ext>` and `<slug>-<size>.jpg` for every size (square, portrait, poster, share, vault, blog) |
| "Replace this crop" on one size | just `<slug>-<size>.jpg` |

- Files are **overwritten** on the next upload, so the folder always holds the current set.
- **Remove** on the form does **not** delete the Dropbox copies. The Dropbox folder is the archive.
- **Save to Dropbox** (beside Remove) sends the whole set again. Use it for images uploaded before this existed, or to retry.
- It reads the **saved** Dropbox field. Type a link and Save before pressing the button.
- The image is saved on this server first, so any Dropbox problem is a toast and never fails the upload.

## What the Dropbox field may hold

The field is "link or notes". The first dropbox.com link in it is used:

- **A share link to a folder** (`https://www.dropbox.com/scl/fo/…`). The API turns it into a path. The folder must be in this Dropbox account (not someone else's shared folder).
- **A `dropbox.com/home/…` link**, copied from the browser's address bar.
- **A plain path** starting with `/`, e.g. `/Elimination Puzzles/the-code-isnt`.

A link to a single file is refused by name.

## One-time setup

1. Go to <https://www.dropbox.com/developers/apps> → **Create app** → **Scoped access** → **Full Dropbox**. Name it (e.g. "Project Tracker").
2. On the app's **Permissions** tab, tick **`files.content.write`** and **`sharing.read`**, then **Submit**. (Do this before step 3; a token only carries the scopes that were ticked when it was made.)
3. On the **Settings** tab, copy the **App key** and **App secret**.
4. Run the helper on your own computer:

   ```bash
   powershell.exe -NoProfile -ExecutionPolicy Bypass -File "C:\Development\Project-Tracker\docs\dropbox-refresh-token.ps1"
   ```

   It asks for the app key and secret, opens Dropbox in your browser, and asks for the code Dropbox shows after you click **Allow**. The code works once, for a few minutes. If it has expired, run the helper again.
5. The helper prints three `define(...)` lines. The refresh token in them does not expire.
6. Add those three lines to the end of **`config/integrations.php` on the live server** (the file is gitignored and uploaded by hand). If it already has `DROPBOX_` lines, replace them.

The server swaps the refresh token for a 4-hour access token when it needs one and keeps it in the temp dir (`pt-outbound/dropbox-token.json`). If the app is deleted or its access is removed in Dropbox, the toast says the saved login was refused; repeat steps 4–6.

## Code

- `lib/dropbox.php`: the token, the folder lookup, `create_folder_v2`, `files/upload`. `projectImagesToDropbox()` is the entry point. Every call goes through `outboundExec()` (`lib/outbound.php`).
- `api/dropbox-images.php`: `POST {projectId, variant?}`. Always 200 with `{ok, skipped, reason, folder, saved, failed}`.
- `saveImagesToDropbox()` in `js/project-form.js`: called after every upload and by the button.
- `PROJECT_IMAGE_DROPBOX_FOLDER` in `config/project-images.php`: the subfolder name.
