-- ============================================================
-- Project Tracker - PriceHistory.changedBy
-- Run against: dbs15601515
--
-- Adds:
--   1. PriceHistory.changedBy - which SURFACE made the change.
--
-- Companion to sql/032. Price is NOT writable from MCP (see the "deliberately
-- out of scope" note in mcp.php - a wrong AI-driven price feeds Etsy revenue
-- attribution), so every row here says 'admin' today. The column exists anyway
-- so the three history tables answer the same question the same way, and so a
-- future narrow tool does not need its own migration to be auditable.
-- ============================================================

ALTER TABLE PriceHistory
    ADD COLUMN changedBy VARCHAR(20) NOT NULL DEFAULT 'admin' AFTER newPrice;
