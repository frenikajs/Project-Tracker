-- ============================================================================
-- sql/027_links.sql — one-off pretty links.
--
-- A link that belongs to nobody: a supplier page, a tutorial, an affiliate
-- URL, a Google form — something worth handing out behind a short, clean
-- frenikadevon.com address without inventing a project to hang it on.
--
--     https://frenikadevon.com/go/link/summer-sale
--
-- It rides the SAME redirector as the product links (docs/pretty-links.md):
-- `link` is simply a channel whose target lives here instead of in a Details
-- column, so nothing on frenikadevon.com changes.
--
-- `slug` is UNIQUE, and that uniqueness is scoped to this table only — it does
-- NOT collide with Projects.slug. /go/etsy/<slug> and /go/link/<slug> are
-- resolved by different queries, so a link may share a name with a project
-- without either one shadowing the other.
--
-- Safe to re-run.
-- ============================================================================

CREATE TABLE IF NOT EXISTS Links (
  linkID      INT AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(150)  NOT NULL,
  slug        VARCHAR(150)  NOT NULL,
  url         VARCHAR(2000) NOT NULL,
  dateCreated DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  lastUpdated DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_links_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
