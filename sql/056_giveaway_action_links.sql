-- ============================================================
-- Project Tracker — A giveaway entry action can carry a link
-- Run against: dbs15601515
--
-- GiveawayEntryActions.url: the post or profile the action happens on (the
-- Instagram post to comment on, the account to follow). The feed sends it as
-- entryActions[].url and frenikadevon's giveaway page draws "Go to <platform>"
-- after the action. Optional; an action without one shows no link.
-- Before this file runs, a save that gives an action a link is refused by name.
-- ============================================================

ALTER TABLE GiveawayEntryActions ADD COLUMN url VARCHAR(500) NULL AFTER instruction;
