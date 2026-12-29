// ============================================================================
// js/create-project.js — create a project from something planned: a row of the
// release plan (Registry > Planning, js/registry.js) or an idea (js/ideas.js).
//
// It uses the same endpoints the project form saves through, in an order that
// never orphans the project: the project itself, the link back to what it came
// from, then its details, then its stores. Only a failure of the first one
// throws (nothing was written); later ones come back as `problems`, because the
// project exists by then and pressing the button again would make a second one.
// ============================================================================

const LONG_SLUG_TYPES = ['Online Puzzle', 'Interactive Mystery'];   // api/projects.php LONG_SLUG_TYPES

function trackerSlugMax(type) { return LONG_SLUG_TYPES.includes(type) ? 100 : 27; }

// The slug a name gives, cut back to a whole word at the type's limit.
function trackerSlug(name, type) {
  let s = String(name || '').toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/['’]/g, '')
    .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
  const max = trackerSlugMax(type);
  if (s.length > max) {
    s = s.slice(0, max + 1);
    s = s.includes('-') && s.lastIndexOf('-') > 0 ? s.slice(0, s.lastIndexOf('-')) : s.slice(0, max);
    s = s.replace(/-+$/, '');
  }
  return s;
}

async function trackerSend(method, url, body) {
  const res = await fetch(url, { method, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
  return data;
}

/**
 * v:   projectName, slug, productType, channelID, season, notes, releaseDate,
 *      patreonDate, accessLiveDate.
 * ctx: kindOf(type)      'puzzle' | 'mystery' | 'escape_room' (online) | 'printable_escape' | 'scavenger_hunt' (printable) | 'puzzle_book' | 'other'
 *      defaultsOf(type)  the registry's default platforms [{platformID, role}]
 *      platforms         [{platformID, slug}]
 *      link              {label, run(projectID)}
 *      dateRequired      false when the launch date may be left for later
 * Returns {project, problems: ['saving its stores (reason)', ...]}.
 */
async function createTrackerProject(v, ctx) {
  const type = v.productType;
  if (!v.projectName) throw new Error('A project name is required.');
  if (!type) throw new Error('Pick a type.');
  const slug = (v.slug || '').toLowerCase();
  if (slug && !/^[a-z0-9]+(-[a-z0-9]+)*$/.test(slug)) throw new Error('The slug may hold only lowercase letters, digits and single hyphens.');
  if (slug.length > trackerSlugMax(type)) throw new Error(`The slug is ${slug.length} characters; ${type} allows ${trackerSlugMax(type)}.`);
  const launch = v.releaseDate || null;
  if (!launch && ctx.dateRequired !== false) throw new Error('A launch date is required.');
  const slugOf = id => ctx.platforms.find(p => Number(p.platformID) === Number(id))?.slug || '';
  const escape = ctx.kindOf(type) === 'escape_room';
  const book = ctx.kindOf(type) === 'puzzle_book';
  const patreon = escape || book ? null : (v.patreonDate || null);

  // Where the launch date lives: the Etsy column when the type sells on Etsy
  // (or has no registry defaults), the launch store's row otherwise, and an
  // escape room's Early Release field.
  const defaults = ctx.defaultsOf(type);
  const sellsOnEtsy = !defaults.length || defaults.some(d => slugOf(d.platformID) === 'etsy');
  const etsyDate = !escape && sellsOnEtsy ? launch : null;

  // 1. The project. Nothing is written if this fails.
  let project;
  try {
    project = await trackerSend('POST', '/api/projects.php', {
      projectName: v.projectName, slug: slug || undefined, status: 'Backlog', releaseDate: etsyDate,
      patreonReleaseDate: patreon, productType: type, channelID: v.channelID ? Number(v.channelID) : null,
    });
  } catch (e) { throw new Error(`The project could not be created: ${e.message}`); }
  const pid = project.projectID;
  const problems = [];
  const step = async (label, run) => { try { await run(); } catch (e) { problems.push(`${label} (${e.message})`); } };

  // 2. The link. 3. Details. 4. The stores.
  await step(ctx.link.label, () => ctx.link.run(pid));
  await step('saving its type, season and notes', () => {
    const details = { productType: type };
    if (v.season) details.season = v.season;
    if (v.notes) details.notes = v.notes;
    if (escape) { details.earlyReleaseDate = launch; details.accessLiveDate = v.accessLiveDate || null; }
    return trackerSend('PUT', `/api/details.php?id=${pid}`, details);
  });
  if (defaults.length) {
    const rows = [];
    defaults.forEach(d => {
      const s = slugOf(d.platformID);
      if (s === 'patreon' && !patreon && launch) return;             // no early access asked for
      const own = s === 'etsy' || s === 'patreon';                   // their dates live in the project's columns
      rows.push({ platformID: d.platformID, role: d.role, status: 'planned',
        plannedDate: own ? null : (d.role === 'launch' ? launch : (d.role === 'early_access' ? patreon : null)) });
    });
    const patreonPlatform = ctx.platforms.find(p => p.slug === 'patreon');
    if (patreon && patreonPlatform && !rows.some(x => Number(x.platformID) === Number(patreonPlatform.platformID))) {
      rows.unshift({ platformID: patreonPlatform.platformID, role: 'early_access', status: 'planned', plannedDate: null });
    }
    await step('saving its stores', () => trackerSend('POST', '/api/registry.php?action=save_product_platforms', { projectId: pid, rows }));
  }
  return { project, problems };
}
