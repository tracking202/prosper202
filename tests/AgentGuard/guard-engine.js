/* The reference spend guard: one policy and one decision function, which
   Prosper202\AgentGuard\GuardEngine ports, so GuardEngineParityTest holds the
   port to it. Copied from the guard engine this feature was built from, and
   changed here with the port: a step over max_budget_change_pct or
   max_bid_change_pct asks a person rather than refusing, as the owner decided
   for changes above the limit; the caps add up amounts in micros; the kill
   switch's test of sales against what the policy's line would bring
   (KILL_ALPHA, KILL_MIN_EXPECTED), the caps' counted_budgets and the
   account's month_days_left; and, as the owner decided for every raise,
   any_increase, with max_budget_cut_pct for the cuts. Pure, no DOM. */
'use strict';

const KINDS = ['read', 'budget', 'bid', 'pause', 'enable', 'create', 'delete', 'other'];
const ACTIONS = ['allow', 'check', 'ask', 'deny'];
const AUDIT_FIELDS = ['ts', 'agent', 'tool', 'kind', 'campaign', 'from', 'to', 'change_pct', 'decision', 'executed', 'mode', 'reasons', 'args', 'policy_version'];

const num = v => (typeof v === 'number' ? v : typeof v === 'string' && v.trim() !== '' ? Number(v) : NaN);
const toMs = v => (typeof v === 'number' ? v : Date.parse(String(v)));
const r1 = x => Math.round(x * 10) / 10;
function median(a) { const s = a.slice().sort((x, y) => x - y), n = s.length; return n ? (n % 2 ? s[(n - 1) / 2] : (s[n / 2 - 1] + s[n / 2]) / 2) : 0; }

const KILL_ALPHA = 0.01 / 24, KILL_MIN_EXPECTED = 5;

function lnGamma(x) {
  const p = [0.99999999999980993, 676.5203681218851, -1259.1392167224028, 771.32342877765313, -176.61502916214059, 12.507343278686905, -0.13857109526572012, 9.9843695780195716e-6, 1.5056327351493116e-7];
  x -= 1; let sum = p[0]; for (let i = 1; i < 9; i++) sum += p[i] / (x + i);
  const t = x + 7.5; return 0.5 * Math.log(2 * Math.PI) + (x + 0.5) * Math.log(t) - t + Math.log(sum);
}
function gammaQ(a, x) {
  if (x <= 0) return 1;
  const front = Math.exp(-x + a * Math.log(x) - lnGamma(a));
  if (x < a + 1) {
    let ap = a, del = 1 / a, sum = del;
    for (let i = 0; i < 1000; i++) { ap += 1; del *= x / ap; sum += del; if (Math.abs(del) < Math.abs(sum) * 1e-15) break; }
    return Math.max(0, 1 - sum * front);
  }
  const tiny = 1e-300; let b = x + 1 - a, c = 1 / tiny, d = 1 / b, h = d;
  for (let i = 1; i < 1000; i++) {
    const an = -i * (i - a); b += 2; d = an * d + b; if (Math.abs(d) < tiny) d = tiny; c = b + an / c; if (Math.abs(c) < tiny) c = tiny;
    d = 1 / d; const del = d * c; h *= del; if (Math.abs(del - 1) < 1e-15) break;
  }
  return front * h;
}
const poissonCdf = (x, mean) => (mean <= 0 ? 1 : gammaQ(x + 1, mean));

function killStatus(policy, state) {
  const k = policy.kill_switch || {};
  if (state.killed) return { tripped: true, code: 'kill_manual', text: 'The kill switch is on.' };
  const hours = (state.kill_hours || []).slice(-(k.hours || 6));
  let spend = 0, arrived = 0, sales = 0, value = 0;
  for (const h of hours) { const s = num(h.spend) || 0; spend += s; arrived += s * Math.min(1, Math.max(0, num(h.arrived) || 0)); sales += num(h.sales) || 0; value += num(h.value) || 0; }
  if (!hours.length || spend < (k.min_spend || 0)) return { tripped: false };
  const over = ' over ' + hours.length + ' hours of clicks old enough to judge';
  if (k.target_cpa > 0 && k.cpa_multiple > 0) {
    const expected = arrived / (k.target_cpa * k.cpa_multiple), seen = Math.floor(Math.max(0, sales));
    if (expected >= KILL_MIN_EXPECTED && poissonCdf(seen, expected) < KILL_ALPHA) {
      const at = num(k.cpa_multiple) === 1 ? 'the ' + k.target_cpa + ' target' : k.cpa_multiple + 'x the ' + k.target_cpa + ' target';
      return { tripped: true, code: 'kill_cpa', text: seen + (seen === 1 ? ' sale where ' : ' sales where ') + r1(expected) + ' were expected at a cost per sale of ' + at + ', on ' + r1(spend) + ' of spend' + over + ': at that cost per sale so few comes by chance less than once in 2,400 checks.' };
    }
  }
  const disp = num(state.sale_value_dispersion);
  if (k.roas_floor > 0 && disp > 0 && isFinite(disp)) {
    const ev = k.roas_floor * arrived;
    if (ev / disp >= KILL_MIN_EXPECTED && poissonCdf(Math.max(0, value) / disp, ev / disp) < KILL_ALPHA) return { tripped: true, code: 'kill_roas', text: 'Sales worth ' + r1(value) + ' where ' + r1(ev) + ' were expected at the ' + k.roas_floor + 'x return floor, on ' + r1(spend) + ' of spend' + over + ': at that return so little comes by chance less than once in 2,400 checks.' };
  }
  return { tripped: false };
}

function anomaly(policy, state) {
  const a = policy.anomaly || {}, h = state.hours || [], b = a.baseline_hours || 24;
  if (!(a.spend_multiple > 0) || h.length < b + 1) return null;
  const last = num(h[h.length - 1].spend) || 0, med = median(h.slice(-(b + 1), -1).map(x => num(x.spend) || 0));
  return med > 0 && last > a.spend_multiple * med ? { code: 'anomaly', text: 'Spend in the last full hour (' + r1(last) + ') is over ' + a.spend_multiple + 'x the usual hour (' + r1(med) + ').' } : null;
}

function evaluate(policy, call, state) {
  state = state || {};
  const deny = [], ask = [], info = [];
  const tool = String(call && call.tool || ''), args = (call && call.args) || {};
  const t = (policy.tools || {})[tool];
  const out = (decision, extra) => Object.assign({ decision, tool, kind: t ? t.kind : 'other', mode: policy.mode === 'enforce' ? 'enforce' : 'dry_run', reasons: deny.concat(ask, info) }, extra || {});
  if (!t) { const d = ACTIONS.includes(policy.default_action) && policy.default_action !== 'check' ? policy.default_action : 'ask'; (d === 'deny' ? deny : ask).push({ code: 'unknown_tool', text: tool + ' isn’t in the policy.' }); return out(d); }
  if (t.action === 'deny') { deny.push({ code: 'tool_denied', text: 'The policy never allows ' + tool + '.' }); return out('deny'); }
  if (t.action === 'allow') return out('allow');
  const kind = t.kind, now = state.now != null ? toMs(state.now) : Date.now();
  if (kind === 'read') return out(t.action === 'ask' ? 'ask' : 'allow');
  const id = t.campaign_arg ? args[t.campaign_arg] : undefined, key = id == null ? '' : String(id);
  const scale = num(t.scale) > 0 ? num(t.scale) : 1;
  const raw = t.value_arg ? num(args[t.value_arg]) : NaN, to = raw / scale, okTo = to >= 0 && isFinite(to);
  let from = NaN, pct = null;
  const kill = killStatus(policy, state);
  const grows = kind === 'enable' || kind === 'create';
  if (kill.tripped && kind !== 'pause') deny.push({ code: kill.code, text: kill.text + ' Only pausing is allowed until a person resets it.' });
  const recent = (state.changes || []).filter(c => now - toMs(c.ts) < 86400000);
  const S = policy.steps || {}, C = policy.caps || {}, A = policy.approval || {};
  if (kind !== 'pause' && S.max_changes_per_24h > 0 && recent.length >= S.max_changes_per_24h) deny.push({ code: 'too_many_changes', text: recent.length + ' changes in the last 24 hours; the limit is ' + S.max_changes_per_24h + '.' });
  let up = false;
  if (kind === 'budget' || kind === 'bid') {
    const cur = kind === 'budget' ? state.budgets : state.bids;
    from = cur && key in cur ? num(cur[key]) : NaN;
    if (!okTo) deny.push({ code: 'bad_value', text: 'Can’t read the new value from ' + (t.value_arg || 'the arguments') + '.' });
    else if (!(from >= 0)) ask.push({ code: 'unknown_current', text: 'The current ' + kind + ' for ' + (key || 'this item') + ' isn’t known, so the size of the change can’t be checked.' });
    else if (to > from) {
      up = true;
      pct = from > 0 ? (to - from) / from * 100 : Infinity;
      if (A.any_increase !== false) ask.push({ code: 'any_increase', text: 'Raises the ' + kind + ' from ' + r1(from) + ' to ' + r1(to) + '; every raise needs a person’s yes.' });
      const max = kind === 'budget' ? S.max_budget_change_pct : S.max_bid_change_pct;
      if (max > 0 && pct > max + 1e-9) ask.push({ code: 'step_too_big', text: 'Raises the ' + kind + ' by ' + (isFinite(pct) ? r1(pct) + '%' : 'more than 100%') + '; the most per step is ' + max + '% (up to ' + r1(from * (1 + max / 100)) + ').' });
    }
    if (kind === 'budget' && okTo && to < from && S.max_budget_cut_pct > 0) {
      const had = Math.max(from, ...recent.filter(c => c.budget_from != null && c.campaign != null && String(c.campaign) === key).map(c => num(c.budget_from) || 0)), cut = (had - to) / had * 100;
      if (cut > S.max_budget_cut_pct + 1e-9) ask.push({ code: 'cut_too_big', text: 'Lowers the budget to ' + r1(to) + ', ' + r1(cut) + '% under the most it had in the last 24 hours (' + r1(had) + '); cuts over ' + S.max_budget_cut_pct + '% a day need a person’s yes.' });
    }
    if (kind === 'budget' && up) {
      if (C.campaign_daily_budget > 0 && to > C.campaign_daily_budget) deny.push({ code: 'campaign_cap', text: 'A daily budget of ' + r1(to) + ' is over the ' + C.campaign_daily_budget + ' cap per campaign.' });
      if (A.budget_increase_over > 0 && to - from > A.budget_increase_over) ask.push({ code: 'big_increase', text: 'Adds ' + r1(to - from) + ' a day; increases over ' + A.budget_increase_over + ' need a person’s yes.' });
    }
  }
  if (grows) {
    up = true;
    if (A.new_spend !== false) ask.push({ code: 'new_spend', text: (kind === 'create' ? 'Creating' : 'Turning on') + ' something that spends needs a person’s yes.' });
    if (kind === 'create' && t.value_arg && !okTo) ask.push({ code: 'bad_value', text: 'No daily budget found in ' + t.value_arg + '.' });
    if (kind === 'create' && okTo && to > 0 && C.campaign_daily_budget > 0 && to > C.campaign_daily_budget) deny.push({ code: 'campaign_cap', text: 'A daily budget of ' + r1(to) + ' is over the ' + C.campaign_daily_budget + ' cap per campaign.' });
    const pausedAt = kind === 'enable' && key in (state.paused_budgets || {}) ? num(state.paused_budgets[key]) || 0 : 0;
    if (pausedAt > 0 && C.campaign_daily_budget > 0 && pausedAt > C.campaign_daily_budget) deny.push({ code: 'campaign_cap', text: 'A daily budget of ' + r1(pausedAt) + ' is over the ' + C.campaign_daily_budget + ' cap per campaign.' });
  }
  if (up) {
    const counted = state.counted_budgets || state.budgets || {};
    const micros = (value) => Math.sign(value) * Math.round(Math.abs(value) * 1000000);
    let total = 0; for (const k of Object.keys(counted)) total += micros(num(counted[k]) || 0);
    if (kind === 'budget' && from >= 0) total += Math.max(0, micros(to) - micros(key in counted ? num(counted[key]) || 0 : from));
    else if (kind === 'create' && okTo && to > 0) total += micros(to);
    else if (kind === 'enable' && key in (state.paused_budgets || {}) && !(key in counted)) total += micros(num(state.paused_budgets[key]) || 0);
    const today = num(state.spend_today) || 0, month = num(state.spend_month) || 0;
    if (C.daily_spend > 0 && micros(today) >= micros(C.daily_spend)) deny.push({ code: 'daily_cap_spent', text: 'Today’s spend (' + r1(today) + ') has reached the ' + C.daily_spend + ' daily cap.' });
    else if (C.daily_spend > 0 && kind !== 'bid' && total > micros(C.daily_spend)) deny.push({ code: 'daily_cap', text: 'Daily budgets would add up to ' + r1(total / 1000000) + ', over the ' + C.daily_spend + ' daily cap.' });
    if (C.monthly_spend > 0) {
      const d = new Date(now), dim = new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + 1, 0)).getUTCDate(), left = Number.isInteger(state.month_days_left) ? state.month_days_left : dim - d.getUTCDate();
      const proj = micros(month) + Math.max(0, total - micros(today)) + total * left;
      if (kind !== 'bid' && proj > micros(C.monthly_spend)) deny.push({ code: 'monthly_cap', text: 'At these budgets the month would end near ' + r1(proj / 1000000) + ', over the ' + C.monthly_spend + ' monthly cap.' });
    }
    const an = anomaly(policy, state); if (an) ask.push(an);
    if (S.cooldown_hours > 0 && key) {
      const last = (state.changes || []).filter(c => String(c.campaign) === key).map(c => toMs(c.ts)).sort((x, y) => y - x)[0];
      if (last != null && now - last < S.cooldown_hours * 3600000) ask.push({ code: 'cooldown', text: key + ' was changed ' + r1((now - last) / 3600000) + ' hours ago; the cooldown is ' + S.cooldown_hours + ' hours.' });
    }
  }
  if (kind === 'delete') ask.push({ code: 'delete', text: 'Deleting can’t be undone.' });
  if (kind === 'other') ask.push({ code: 'other', text: 'The policy has no rule for what ' + tool + ' does.' });
  if (t.action === 'ask') ask.push({ code: 'tool_ask', text: 'The policy asks a person before ' + tool + '.' });
  const extra = { campaign: key || null, from: from >= 0 ? from : null, to: okTo ? to : null, change_pct: pct == null ? null : isFinite(pct) ? r1(pct) : null };
  return out(deny.length ? 'deny' : ask.length ? 'ask' : 'allow', extra);
}

function logEntry(policy, call, res, executed, agent, now) {
  const all = { ts: new Date(now != null ? toMs(now) : Date.now()).toISOString(), agent: agent || '', tool: res.tool, kind: res.kind, campaign: res.campaign == null ? null : res.campaign, from: res.from == null ? null : res.from, to: res.to == null ? null : res.to, change_pct: res.change_pct == null ? null : res.change_pct, decision: res.decision, executed: !!executed, mode: res.mode, reasons: res.reasons.map(r => r.code + ': ' + r.text), args: (call && call.args) || {}, policy_version: policy.version || 1 };
  const keep = Array.isArray(policy.audit) && policy.audit.length ? policy.audit : AUDIT_FIELDS, e = {};
  for (const f of AUDIT_FIELDS) if (keep.includes(f)) e[f] = all[f];
  return e;
}

function validatePolicy(p) {
  const e = [];
  const pos = (v, name) => { if (v != null && !(typeof v === 'number' && v >= 0 && isFinite(v))) e.push(name + ' must be a number of 0 or more.'); };
  if (!p || typeof p !== 'object') return ['The policy must be a JSON object.'];
  if (!['enforce', 'dry_run'].includes(p.mode)) e.push('mode must be enforce or dry_run.');
  for (const g of ['caps', 'steps', 'approval', 'kill_switch', 'anomaly']) for (const k of Object.keys(p[g] || {})) if (k !== 'new_spend' && k !== 'any_increase') pos(p[g][k], g + '.' + k);
  for (const [n, t] of Object.entries(p.tools || {})) {
    if (!KINDS.includes(t.kind)) e.push(n + ': kind must be one of ' + KINDS.join(', ') + '.');
    if (!ACTIONS.includes(t.action)) e.push(n + ': action must be allow, check, ask or deny.');
    if ((t.kind === 'budget' || t.kind === 'bid') && t.action === 'check' && !t.value_arg) e.push(n + ': a ' + t.kind + ' tool needs value_arg, the argument that holds the new value.');
    if ((t.kind === 'budget' || t.kind === 'bid') && t.action === 'check' && !t.campaign_arg) e.push(n + ': a ' + t.kind + ' tool needs campaign_arg, the argument that names what changes.');
  }
  return e;
}

module.exports = { KINDS, ACTIONS, AUDIT_FIELDS, killStatus, anomaly, evaluate, logEntry, validatePolicy };
