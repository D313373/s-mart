/** Repair cases: one Discord forum post per service tag; notes, parts and tracking live in the DB and on the post's card. */
import { loadRoleSettings, storedApiKey } from "./role-model-config";
import { execFile } from "node:child_process";
import { promisify } from "node:util";
import { writeFile, readFile, unlink } from "node:fs/promises";
import { randomBytes } from "node:crypto";
type Obj = Record<string, unknown>;

const apiBase = () => (process.env.SMART_API_BASE ?? "https://api.example.com/v1").replace(/\/$/, "");
const apiToken = () => process.env.SMART_API_TOKEN || process.env.SMART_MCP_TOKEN || "";
const discordBase = () => (process.env.DISCORD_API_BASE ?? "https://discord.com/api/v10").replace(/\/$/, "");

export const REPAIR_STATUS_LABEL: Record<string, string> = {
  diagnosing: "Diagnosing",
  waiting_on_parts: "Waiting on parts",
  parts_ordered: "Parts ordered",
  ready_to_return: "Ready to return",
  closed: "Closed",
};

export const REPAIR_FLAG_LABEL: Record<string, string> = {
  needs_cloned: "Needs cloned",
  needs_unenrolled: "Needs unenrolled",
  needs_drivers: "Needs drivers",
  needs_firmware: "Needs firmware",
};
const flagsOf = (c: Obj) => String(c.flags ?? "").split(",").map((x) => x.trim()).filter((x) => x in REPAIR_FLAG_LABEL);

export const repairsChannelId = () => (process.env.DISCORD_CHANNEL_REPAIRS ?? "").trim();

export async function repairApi(method: string, path: string, body?: Obj): Promise<{ ok: boolean; status: number; data: Obj }> {
  const r = await fetch(`${apiBase()}${path}`, {
    method,
    headers: { Authorization: `Bearer ${apiToken()}`, "Content-Type": "application/json" },
    body: body ? JSON.stringify(body) : undefined,
    signal: AbortSignal.timeout(20_000),
  });
  const text = await r.text();
  let data: Obj = {};
  try { data = text ? (JSON.parse(text) as Obj) : {}; } catch { data = { error: text.slice(0, 200) }; }
  return { ok: r.ok, status: r.status, data };
}

async function discord(method: string, path: string, body?: Obj): Promise<{ ok: boolean; status: number; data: Obj }> {
  const r = await fetch(`${discordBase()}${path}`, {
    method,
    headers: { Authorization: `Bot ${process.env.DISCORD_BOT_TOKEN ?? ""}`, "Content-Type": "application/json" },
    body: body ? JSON.stringify(body) : undefined,
    signal: AbortSignal.timeout(20_000),
  });
  const text = await r.text();
  let data: Obj = {};
  try { data = text ? (JSON.parse(text) as Obj) : {}; } catch { data = {}; }
  return { ok: r.ok, status: r.status, data };
}

const money = (minor: unknown) => (minor == null || minor === "" ? "" : ` · $${(Number(minor) / 100).toFixed(2)}`);

export function repairCard(d: Obj): string {
  const c = (d.case ?? {}) as Obj;
  const notes = ((d.notes ?? []) as Obj[]).slice(-6);
  const parts = (d.parts ?? []) as Obj[];
  const lines: string[] = [
    `**Repair case ${String(c.service_tag)}**${c.model ? ` · ${String(c.model)}` : ""}`,
    `Status: **${REPAIR_STATUS_LABEL[String(c.status)] ?? String(c.status)}**`,
  ];
  const fl = flagsOf(c);
  if (fl.length) lines.push(`Needs: ${fl.map((f) => REPAIR_FLAG_LABEL[f]?.replace("Needs ", "")).join(", ")}`);
  if (c.summary) lines.push(`Diagnosis: ${String(c.summary)}`);
  lines.push("", "**Parts**");
  if (!parts.length) lines.push("_none yet_");
  for (const p of parts) {
    const pn = p.part_number ? ` ${String(p.part_number)}${Number(p.part_number_confirmed) ? "" : " (unconfirmed)"}` : "";
    const ship = p.tracking_number ? ` · ${p.carrier ? `${String(p.carrier)} ` : ""}${String(p.tracking_number)}` : "";
    const link = p.listing_url ? ` · <${String(p.listing_url)}>` : "";
    lines.push(`- #${String(p.id)} ${String(p.part_name)}${pn} · ${String(p.status)}${money(p.price_minor)}${p.order_ref ? ` · order ${String(p.order_ref)}` : ""}${ship}${link}`);
  }
  const media = (d.media ?? []) as Obj[];
  if (media.length) lines.push("", `**Photos** ${media.length} saved (drop more images in this post to add them)`);
  let res: Array<{ label?: string; url?: string }> = [];
  try { res = JSON.parse(String(c.resources ?? "[]")) as Array<{ label?: string; url?: string }>; } catch { res = []; }
  if (Array.isArray(res) && res.length) {
    lines.push("", "**Resources**");
    for (const r of res) if (r.label && r.url) lines.push(`- [${String(r.label)}](${String(r.url)})`);
  }
  lines.push("", "**Recent notes**");
  if (!notes.length) lines.push("_none yet_");
  for (const n of notes) lines.push(`- ${String(n.created_at).slice(5, 16)} ${n.author ? `${String(n.author)}: ` : ""}${String(n.body).slice(0, 240)}`);
  if (c.sent_to_intake_at) lines.push("", `_Sent to #intake ${String(c.sent_to_intake_at).slice(0, 16)}_`);
  lines.push("", "_Reply in this post: add notes, parts, photos, status; ask for part numbers or eBay prices._");
  const text = lines.join("\n");
  return text.length <= 1950 ? text : `${text.slice(0, 1920)}\n…(trimmed)`;
}

let tagCache: { at: number; ids: Record<string, string> } | undefined;
async function forumTagIds(): Promise<Record<string, string>> {
  if (tagCache && Date.now() - tagCache.at < 5 * 60_000) return tagCache.ids;
  const r = await discord("GET", `/channels/${repairsChannelId()}`);
  const ids: Record<string, string> = {};
  for (const t of ((r.data.available_tags ?? []) as Obj[])) ids[String(t.name).toLowerCase()] = String(t.id);
  tagCache = { at: Date.now(), ids };
  return ids;
}

/** Re-render the post's first message and set its status tag from the case data. */
export async function refreshRepairPost(d: Obj): Promise<boolean> {
  const c = (d.case ?? {}) as Obj;
  const thread = String(c.discord_thread_id ?? "");
  if (!thread) return false;
  const cardMsg = String(c.card_message_id ?? "") || thread;
  const edit = await discord("PATCH", `/channels/${thread}/messages/${cardMsg}`, { content: repairCard(d), allowed_mentions: { parse: [] } });
  const ids = await forumTagIds().catch(() => ({} as Record<string, string>));
  const names = [REPAIR_STATUS_LABEL[String(c.status)] ?? "", ...flagsOf(c).map((f) => REPAIR_FLAG_LABEL[f] ?? "")];
  const tagIds = names.map((n) => ids[n.toLowerCase()]).filter(Boolean);
  if (tagIds.length) await discord("PATCH", `/channels/${thread}`, { applied_tags: tagIds.slice(0, 5) });
  return edit.ok;
}

/** Create the case in the DB and its forum post; returns the case data. */
export async function openRepair(tag: string, model: string, by: string): Promise<{ ok: boolean; error?: string; data?: Obj; threadId?: string }> {
  const forum = repairsChannelId();
  if (!forum) return { ok: false, error: "DISCORD_CHANNEL_REPAIRS is not set (create a forum channel named repairs and set its id)" };
  const created = await repairApi("POST", "/repairs", { service_tag: tag, model, created_by: by });
  if (!created.ok) return { ok: false, error: created.status === 409 ? `A case for ${tag.toUpperCase()} already exists` : String(created.data.error ?? created.status) };
  const t = tag.toUpperCase();
  const asset = await enrichFromDell(t).catch(() => null);
  if (asset?.model && (looksRegulatory(model) || asset.model.length > model.length)) model = asset.model;
  const ids = await forumTagIds().catch(() => ({} as Record<string, string>));
  const post = await discord("POST", `/channels/${forum}/threads`, {
    name: `${t}${model ? ` · ${model}` : ""}`.slice(0, 100),
    applied_tags: ids["diagnosing"] ? [ids["diagnosing"]] : [],
    message: { content: repairCard(created.data), allowed_mentions: { parse: [] } },
  });
  if (!post.ok) return { ok: false, error: `Discord refused to create the post (${post.status}): ${JSON.stringify(post.data).slice(0, 160)}` };
  const threadId = String(post.data.id);
  const patched = await repairApi("PATCH", `/repairs/${t}`, { discord_thread_id: threadId });
  return { ok: true, data: patched.data, threadId };
}

/** Resolve a case from a Discord thread id or a service tag. */
export async function findRepair(thread?: string | null, tag?: string | null): Promise<{ ok: boolean; status: number; data: Obj }> {
  if (thread) return repairApi("GET", `/repairs/by-thread?id=${encodeURIComponent(thread)}`);
  if (tag) return repairApi("GET", `/repairs/${encodeURIComponent(tag)}`);
  return { ok: false, status: 400, data: { error: "thread or tag required" } };
}

const parentCache = new Map<string, { at: number; isRepair: boolean }>();
/** True when a Discord channel id is a post inside the repairs forum (cached lookups). */
export async function isRepairThread(channelId: string): Promise<boolean> {
  const forum = repairsChannelId();
  if (!forum) return false;
  const hit = parentCache.get(channelId);
  if (hit && Date.now() - hit.at < 30 * 60_000) return hit.isRepair;
  const r = await discord("GET", `/channels/${channelId}`);
  const isRepair = r.ok && String(r.data.parent_id ?? "") === forum;
  parentCache.set(channelId, { at: Date.now(), isRepair });
  return isRepair;
}

let ebayTok: { token: string; exp: number } | undefined;
async function ebayAppToken(): Promise<string> {
  if (ebayTok && Date.now() < ebayTok.exp - 60_000) return ebayTok.token;
  const id = process.env.EBAY_CLIENT_ID ?? "";
  const secret = process.env.EBAY_CLIENT_SECRET ?? "";
  if (!id || !secret) throw new Error("eBay credentials are not configured");
  const r = await fetch("https://api.ebay.com/identity/v1/oauth2/token", {
    method: "POST",
    headers: { "Content-Type": "application/x-www-form-urlencoded", Authorization: `Basic ${Buffer.from(`${id}:${secret}`).toString("base64")}` },
    body: "grant_type=client_credentials&scope=https%3A%2F%2Fapi.ebay.com%2Foauth%2Fapi_scope",
    signal: AbortSignal.timeout(20_000),
  });
  const j = (await r.json()) as { access_token?: string; expires_in?: number };
  if (!j.access_token) throw new Error(`eBay token request failed (${r.status})`);
  ebayTok = { token: j.access_token, exp: Date.now() + (j.expires_in ?? 7200) * 1000 };
  return ebayTok.token;
}

/** Live eBay listings for a part number, cheapest first (read-only Browse API). */
export async function searchParts(q: string, limit = 15): Promise<Obj> {
  const token = await ebayAppToken();
  const url = `https://api.ebay.com/buy/browse/v1/item_summary/search?q=${encodeURIComponent(q)}&sort=price&limit=${Math.min(Math.max(limit, 1), 50)}`;
  const r = await fetch(url, { headers: { Authorization: `Bearer ${token}`, "X-EBAY-C-MARKETPLACE-ID": "EBAY_US" }, signal: AbortSignal.timeout(25_000) });
  const j = (await r.json()) as { itemSummaries?: Obj[]; total?: number; errors?: unknown };
  if (!r.ok) return { ok: false, status: r.status, error: JSON.stringify(j.errors ?? j).slice(0, 200) };
  const items = (j.itemSummaries ?? []).map((i) => {
    const price = (i.price ?? {}) as Obj;
    const ship = (((i.shippingOptions ?? []) as Obj[])[0]?.shippingCost ?? {}) as Obj;
    return {
      itemId: i.itemId,
      title: i.title,
      price: price.value,
      currency: price.currency,
      shipping: ship.value ?? null,
      condition: i.condition,
      seller: (i.seller as Obj | undefined)?.username,
      feedbackPercent: (i.seller as Obj | undefined)?.feedbackPercentage,
      buyingOptions: i.buyingOptions,
      url: i.itemWebUrl,
    };
  });
  return { ok: true, query: q, total: j.total ?? items.length, sortedBy: "price ascending (before shipping)", items };
}

type Att = { url: string; filename?: string; content_type?: string };
const isImg = (a: Att) => /^image\//.test(a.content_type ?? "") || /\.(jpe?g|png|webp|gif)$/i.test(a.filename ?? "");

/** Save image attachments posted in a repair post to our storage and refresh the card. */
export async function saveRepairPhotos(threadId: string, messageId: string, atts: Att[]): Promise<number> {
  const found = await findRepair(threadId, null);
  if (!found.ok) return 0;
  const tag = String(((found.data.case ?? {}) as Obj).service_tag);
  let saved = 0;
  let last: Obj | undefined;
  for (const a of atts.filter(isImg).slice(0, 10)) {
    try {
      const img = await fetch(a.url, { signal: AbortSignal.timeout(30_000) });
      if (!img.ok) continue;
      const fd = new FormData();
      fd.append("file", new Blob([await img.arrayBuffer()], { type: a.content_type || "image/jpeg" }), a.filename || "photo.jpg");
      const r = await fetch(`${apiBase()}/repairs/${encodeURIComponent(tag)}/media`, { method: "POST", headers: { Authorization: `Bearer ${apiToken()}` }, body: fd, signal: AbortSignal.timeout(60_000) });
      if (r.ok) {
        saved++;
        last = (await r.json()) as Obj;
      }
    } catch {
      // skip this photo
    }
  }
  if (last) await refreshRepairPost(last).catch(() => false);
  if (saved) await discord("PUT", `/channels/${threadId}/messages/${messageId}/reactions/%E2%9C%85/@me`).catch(() => undefined);
  return saved;
}

/** Plain sentences only (no "word:" lines, which intake would read as fields). */
export function intakeText(d: Obj, highlights: string[]): string {
  const c = (d.case ?? {}) as Obj;
  const installed = ((d.parts ?? []) as Obj[]).filter((p) => p.status === "installed");
  const lines = [`Refurbished ${c.model ? String(c.model) : "computer"} (service tag ${String(c.service_tag)}). Repaired and tested in-house.`];
  const facts = [...highlights, ...installed.map((p) => `${String(p.part_name)} replaced${p.part_number ? ` (${String(p.part_number)})` : ""}`)];
  if (facts.length) lines.push("Repair history to mention in the description", ...facts.map((f) => `- ${f}`));
  if (c.summary) lines.push(`What was wrong and fixed - ${String(c.summary)}`);
  return lines.join("\n").slice(0, 1800);
}

/** Post the case's photos and repair history into #intake and run it through the normal intake path. */
export async function sendRepairToIntake(
  d: Obj,
  highlights: string[],
  by: string,
  upload: (msg: Obj) => Promise<void>
): Promise<{ ok: boolean; error?: string; messageId?: string }> {
  const intakeCh = (process.env.DISCORD_CHANNEL_INTAKE ?? "").trim();
  if (!intakeCh) return { ok: false, error: "DISCORD_CHANNEL_INTAKE is not set" };
  const media = ((d.media ?? []) as Obj[]).slice(0, 10);
  if (!media.length) return { ok: false, error: "No photos saved on this case yet: drop photos in the repair post first" };
  const fd = new FormData();
  fd.append("payload_json", JSON.stringify({ content: intakeText(d, highlights), allowed_mentions: { parse: [] } }));
  let n = 0;
  for (const m of media) {
    const img = await fetch(String(m.url), { signal: AbortSignal.timeout(30_000) }).catch(() => undefined);
    if (!img?.ok) continue;
    fd.append(`files[${n}]`, new Blob([await img.arrayBuffer()], { type: String(m.media_type || "image/jpeg") }), String(m.filename || `photo${n}.jpg`));
    n++;
  }
  if (!n) return { ok: false, error: "Could not read the saved photos" };
  const r = await fetch(`${discordBase()}/channels/${intakeCh}/messages`, { method: "POST", headers: { Authorization: `Bot ${process.env.DISCORD_BOT_TOKEN ?? ""}` }, body: fd, signal: AbortSignal.timeout(60_000) });
  const msg = (await r.json().catch(() => ({}))) as Obj;
  if (!r.ok) return { ok: false, error: `Discord refused the intake post (${r.status})` };
  await upload({ ...msg, guild_id: msg.guild_id ?? process.env.DISCORD_GUILD_ID, author: { id: String((msg.author as Obj | undefined)?.id ?? ""), username: by } });
  return { ok: true, messageId: String(msg.id) };
}

const execFileP = promisify(execFile);

/** Resize so VL providers stay under their pixel caps (phone photos are ~12MP, caps are ~5MP). Uses the system python+PIL; falls back to the original bytes. */
async function fitImage(buf: Buffer): Promise<Buffer> {
  if (buf.length < 200_000) return buf;
  const tmp = `/tmp/vl-${randomBytes(6).toString("hex")}`;
  try {
    await writeFile(`${tmp}.bin`, buf);
    const script = [
      "import sys",
      "from PIL import Image",
      "im=Image.open(sys.argv[1])",
      "w,h=im.size",
      "sc=(4000000/float(w*h))**0.5 if w*h>4000000 else 1",
      "im=im.convert('RGB')",
      "im=im.resize((max(1,int(w*sc)),max(1,int(h*sc)))) if sc<1 else im",
      "im.save(sys.argv[2],'JPEG',quality=85)",
    ].join("; ");
    await execFileP("python3", ["-c", script, `${tmp}.bin`, `${tmp}.jpg`], { timeout: 20_000 });
    const out = await readFile(`${tmp}.jpg`);
    // Pixel dimensions are what matter, not byte size: re-encoded JPEGs can be larger in bytes.
    return out;
  } catch {
    return buf;
  } finally {
    await unlink(`${tmp}.bin`).catch(() => undefined);
    await unlink(`${tmp}.jpg`).catch(() => undefined);
  }
}

type DellAsset = { model?: string; shipDate?: string; warrantyEnd?: string };

let dellTok: { token: string; exp: number } | undefined;
async function dellToken(): Promise<string> {
  if (dellTok && Date.now() < dellTok.exp - 60_000) return dellTok.token;
  const id = process.env.DELL_CLIENT_ID ?? "";
  const secret = process.env.DELL_CLIENT_SECRET ?? "";
  const r = await fetch("https://apigtwb2c.us.dell.com/auth/oauth/v2/token", {
    method: "POST",
    headers: { "Content-Type": "application/x-www-form-urlencoded", Authorization: `Basic ${Buffer.from(`${id}:${secret}`).toString("base64")}` },
    body: "grant_type=client_credentials",
    signal: AbortSignal.timeout(15_000),
  });
  if (!r.ok) throw new Error(`dell auth HTTP ${r.status}`);
  const j = (await r.json()) as { access_token?: string; expires_in?: number };
  if (!j.access_token) throw new Error("dell auth returned no token");
  dellTok = { token: j.access_token, exp: Date.now() + (j.expires_in ?? 3600) * 1000 };
  return dellTok.token;
}

/** Official Dell TechDirect API: marketing model, ship date and warranty end for a service tag. Null when unconfigured or unknown. */
export async function dellAssetLookup(tag: string): Promise<DellAsset | null> {
  if (!(process.env.DELL_CLIENT_ID ?? "") || !(process.env.DELL_CLIENT_SECRET ?? "")) return null;
  try {
    const token = await dellToken();
    const r = await fetch(`https://apigtwb2c.us.dell.com/PROD/sbil/eapi/v5/asset-entitlements?servicetags=${encodeURIComponent(tag)}&Method=GET`, {
      headers: { Accept: "application/json", Authorization: `Bearer ${token}` },
      signal: AbortSignal.timeout(15_000),
    });
    if (!r.ok) return null;
    const arr = (await r.json()) as Array<Record<string, unknown>>;
    const a = arr?.[0];
    if (!a) return null;
    const model = String(a.systemDescription ?? a.productLineDescription ?? "").trim() || undefined;
    const shipDate = String(a.shipDate ?? "").slice(0, 10) || undefined;
    const ents = Array.isArray(a.entitlements) ? (a.entitlements as Array<Record<string, unknown>>) : [];
    const ends = ents.map((e) => String(e.endDate ?? "").slice(0, 10)).filter(Boolean).sort();
    return { model, shipDate, warrantyEnd: ends[ends.length - 1] };
  } catch (e) {
    console.error(`[repairs] dell lookup failed for ${tag}: ${e instanceof Error ? e.message : e}`);
    return null;
  }
}

/** True when the model string looks like a regulatory number (P182F) rather than a marketing name (Latitude 3420). */
const looksRegulatory = (m: string) => /^[A-Z]\d{3,4}[A-Z]{0,3}$/i.test(m.trim()) || !m.trim();

/**
 * Fill in the marketing model from Dell's asset API when it beats what we have, note ship/warranty dates,
 * rebuild the resource links and refresh card and post title. No-op without Dell credentials or when the tag is not Dell-shaped.
 */
export async function enrichFromDell(tag: string, makerHint = ""): Promise<DellAsset | null> {
  const t = tag.toUpperCase();
  const dellish = /dell/i.test(makerHint) || (!makerHint && /^[A-Z0-9]{7}$/.test(t));
  if (!dellish) return null;
  const asset = await dellAssetLookup(t);
  if (!asset?.model) return asset;
  const found = await repairApi("GET", `/repairs/${encodeURIComponent(t)}`);
  if (!found.ok) return asset;
  const c = (found.data.case ?? {}) as Obj;
  const cur = String(c.model ?? "");
  const patch: Obj = {};
  let model = cur;
  if (looksRegulatory(cur) || asset.model.length > cur.length) {
    patch.model = asset.model;
    model = asset.model;
  }
  patch.resources = resourceLinks("Dell", t, model);
  const bits = [`Dell asset info: model ${asset.model}`];
  if (asset.shipDate) bits.push(`shipped ${asset.shipDate}`);
  if (asset.warrantyEnd) bits.push(`warranty to ${asset.warrantyEnd}`);
  await repairApi("PATCH", `/repairs/${t}`, patch);
  await repairApi("POST", `/repairs/${t}/notes`, { author: "system", body: bits.join(", ") });
  const thread = String(c.discord_thread_id ?? "");
  if (thread) {
    const info = await discord("GET", `/channels/${thread}`).catch(() => ({ ok: false, status: 0, data: {} }));
    const curName = String((info.data as Obj).name ?? "");
    if (!curName.includes(model)) await discord("PATCH", `/channels/${thread}`, { name: `${t} · ${model}`.slice(0, 100) }).catch(() => undefined);
    if (c.card_message_id) {
      const fresh = await repairApi("GET", `/repairs/${t}`);
      if (fresh.ok) await refreshRepairPost(fresh.data);
    }
  }
  return asset;
}

type MachineInfo = { service_tag?: string; manufacturer?: string; model?: string; serial?: string; product_number?: string; confidence?: string; evidence?: string };

/** Read photos of BIOS screens / labels with the VL role's model. Returns null when the role's provider cannot be called directly here. */
export async function vlReadMachine(photos: Array<{ bytes: Buffer; mime: string }>): Promise<MachineInfo | null> {
  let provider = "", model = "";
  try {
    const vl = loadRoleSettings().roles.vl;
    provider = vl.provider;
    model = vl.model;
  } catch {
    return null;
  }
  const key = storedApiKey(provider) || process.env.AI_GATEWAY_API_KEY || "";
  if (!key) return null;
  const bases: Record<string, string> = {
    ai_gateway: process.env.AI_GATEWAY_BASE_URL || "https://ai-gateway.vercel.sh/v1",
    cline: process.env.CLINE_API_BASE || "https://api.cline.bot/api/v1",
  };
  const base = bases[provider];
  if (!base) return null;
  const content: unknown[] = [
    {
      type: "text",
      text:
        "These photos show a computer's BIOS screens and/or labels. Extract what you can see and reply with strict JSON only:\n" +
        '{"service_tag":"","manufacturer":"","model":"","serial":"","product_number":"","confidence":"high|medium|low","evidence":"what you read"}\n' +
        "Rules: service_tag is a Dell-style 5-12 character alphanumeric tag; use serial for serial numbers; empty string when not visible; never invent characters; read screens and labels literally. Manufacturer examples: Dell, HP, Lenovo.",
    },
  ];
  for (const p of photos) {
    const fitted = await fitImage(p.bytes);
    content.push({ type: "image_url", image_url: { url: `data:image/jpeg;base64,${fitted.toString("base64")}` } });
  }
  const body: Obj = {
    model: model || "meituan/longcat-2.5",
    temperature: 0,
    messages: [{ role: "user", content }],
  };
  const headers: Record<string, string> = { Authorization: `Bearer ${key}`, "Content-Type": "application/json" };
  if (provider === "cline") headers["X-Response-Format"] = "openai";
  try {
    const r = await fetch(`${base.replace(/\/$/, "")}/chat/completions`, { method: "POST", headers, body: JSON.stringify(body), signal: AbortSignal.timeout(90_000) });
    if (!r.ok) {
      console.error(`[repairs] vl read HTTP ${r.status}: ${(await r.text()).slice(0, 160)}`);
      return null;
    }
    const j = (await r.json()) as { choices?: Array<{ message?: { content?: string } }> };
    const text = String(j.choices?.[0]?.message?.content ?? "");
    const m = text.match(/\{.*\}/s);
    if (!m) return null;
    return JSON.parse(m[0]) as MachineInfo;
  } catch (e) {
    console.error(`[repairs] vl read failed: ${e instanceof Error ? e.message.slice(0, 120) : e}`);
    return null;
  }
}

/** Deterministic manufacturer support links. Only links we are sure of are deep; others are honest search links. */
export function resourceLinks(maker: string, tag: string, model: string): Array<{ label: string; url: string }> {
  const out: Array<{ label: string; url: string }> = [];
  const t = encodeURIComponent(tag.toUpperCase());
  const m = encodeURIComponent(model);
  if (/dell/i.test(maker) && tag) {
    out.push({ label: "Dell support, specs & warranty", url: `https://www.dell.com/support/home/en-us/product-support/servicetag/${t}/overview` });
    out.push({ label: "Dell drivers, firmware & downloads", url: `https://www.dell.com/support/home/en-us/product-support/servicetag/${t}/drivers` });
  } else {
    if (/hp|hewlett/i.test(maker)) {
      out.push({ label: "HP PartSurfer (enter serial/product number)", url: "https://partsurfer.hp.com/partsurfer/" });
    }
    if (/lenovo/i.test(maker)) {
      out.push({ label: "Lenovo PC Support", url: "https://pcsupport.lenovo.com/us/en/" });
    }
    if (maker || model) {
      out.push({ label: `Find this model's ${maker || "manufacturer"} support page (search)`, url: `https://www.google.com/search?q=${encodeURIComponent(`${maker} ${model} support drivers downloads`.trim())}` });
    }
  }
  if (/dell/i.test(maker) && model) {
    out.push({ label: "Dell manuals for this model (search)", url: `https://www.google.com/search?q=${encodeURIComponent(`site:dell.com ${model} service manual`)}` });
  }
  return out.slice(0, 6);
}

const asked = new Map<string, number>();
const TAG_RE = /^\s*(?:service\s*tag[:\s-]*)?([A-Z0-9]{5,12})\s*$/i;

type RepairMsg = {
  channel_id: string;
  id: string;
  content?: string;
  author?: { id?: string; username?: string; bot?: boolean };
  attachments?: Array<{ url: string; filename?: string; content_type?: string }>;
};

/** Create a repair case from a human-opened forum post: read the service tag from text or photos, link the thread, post the card with resources. */
export async function ensureRepairCase(msg: RepairMsg): Promise<boolean> {
  const threadId = msg.channel_id;
  const existing = await findRepair(threadId, null);
  if (existing.ok) return true;
  const text = (msg.content ?? "").trim();
  const textTag = text.match(TAG_RE)?.[1]?.toUpperCase() ?? "";
  // The post title is the most deliberate place: "ST: 29J50B3", "service tag X1Y2Z3" or a bare tag.
  let titleTag = "";
  const threadInfo = await discord("GET", `/channels/${threadId}`).catch(() => ({ ok: false, status: 0, data: {} }));
  const title = String((threadInfo.data as Obj).name ?? "");
  const tm = title.match(/(?:\bST|service\s*tag|servicetag)\s*[:#-]\s*([A-Za-z0-9]{5,12})\b/i) ?? (/^[A-Za-z0-9]{5,12}$/.test(title.trim().split(/\s/)[0] ?? "") ? [null, title.trim().split(/\s/)[0]] as unknown as RegExpMatchArray : null);
  if (tm) titleTag = String(tm[1] ?? "").toUpperCase();
  let info: MachineInfo = {};
  const atts = (msg.attachments ?? []).filter(isImg).slice(0, 2);
  if (!titleTag && !textTag && atts.length) {
    const photos: Array<{ bytes: Buffer; mime: string }> = [];
    for (const a of atts) {
      const img = await fetch(a.url, { signal: AbortSignal.timeout(30_000) }).catch(() => undefined);
      if (img?.ok) photos.push({ bytes: Buffer.from(await img.arrayBuffer()), mime: a.content_type || "image/jpeg" });
    }
    if (photos.length) info = (await vlReadMachine(photos)) ?? {};
  }
  const tag = titleTag || textTag || (info.service_tag ?? "").replace(/[^A-Za-z0-9]/g, "").toUpperCase();
  const model = String(info.model ?? "").trim();
  const maker = String(info.manufacturer ?? "").trim();
  if (!tag) {
    if ((Date.now() - (asked.get(threadId) ?? 0)) > 24 * 3600_000) {
      asked.set(threadId, Date.now());
      await discord("POST", `/channels/${threadId}/messages`, {
        content: "I couldn't read a service tag from that. Reply with just the tag or serial (on the bottom label or in the BIOS main page), ideally with a clearer photo of it, and I'll open the case and pull the support links.",
        allowed_mentions: { parse: [] },
      }).catch(() => undefined);
    }
    return false;
  }
  const created = await repairApi("POST", "/repairs", { service_tag: tag, model, created_by: msg.author?.username ?? "staff" });
  if (!created.ok && created.status !== 409) {
    console.error(`[repairs] case create failed: ${JSON.stringify(created.data).slice(0, 160)}`);
    return false;
  }
  const asset = await enrichFromDell(tag, maker).catch(() => null);
  const bestModel = asset?.model && (looksRegulatory(model) || asset.model.length > model.length) ? asset.model : model;
  const bestMaker = maker || (asset?.model ? "Dell" : "");
  const resources = resourceLinks(bestMaker, tag, bestModel);
  await repairApi("PATCH", `/repairs/${tag}`, { discord_thread_id: threadId, resources, ...(bestModel ? { model: bestModel } : {}) });
  const fresh = await repairApi("GET", `/repairs/${tag}`);
  if (!fresh.ok) return false;
  const card = await discord("POST", `/channels/${threadId}/messages`, { content: repairCard(fresh.data), allowed_mentions: { parse: [] } });
  if (card.ok) await repairApi("PATCH", `/repairs/${tag}`, { card_message_id: String(card.data.id ?? "") });
  if (info.evidence || info.confidence) {
    await discord("POST", `/channels/${threadId}/messages`, {
      content: `_Read from your photo (${info.confidence ?? "?"} confidence): ${info.evidence ?? ""}${info.serial ? ` — serial ${info.serial}` : ""}${info.product_number ? ` — product no. ${info.product_number}` : ""}. Correct me with a reply if any of it is wrong._`,
      allowed_mentions: { parse: [] },
    }).catch(() => undefined);
  }
  await discord("PUT", `/channels/${threadId}/messages/${msg.id}/reactions/%E2%9C%85/@me`).catch(() => undefined);
  return true;
}

/** Correct a case's service tag: retag the DB row, regenerate the resource links, rename the post and refresh the card. */
export async function retagRepair(threadOrTag: string, newTag: string): Promise<{ ok: boolean; error?: string; tag?: string }> {
  const nt = newTag.replace(/[^A-Za-z0-9]/g, "").toUpperCase();
  if (!/^[A-Z0-9]{3,24}$/.test(nt)) return { ok: false, error: "invalid service tag" };
  const found = await findRepair(/^\d{15,}$/.test(threadOrTag) ? threadOrTag : null, /^\d{15,}$/.test(threadOrTag) ? null : threadOrTag);
  if (!found.ok) return { ok: false, error: "case not found" };
  const c = (found.data.case ?? {}) as Obj;
  const oldTag = String(c.service_tag);
  if (oldTag === nt) return { ok: true, tag: nt };
  const patched = await repairApi("PATCH", `/repairs/${oldTag}`, { service_tag: nt });
  if (!patched.ok) return { ok: false, error: String(patched.data.error ?? `HTTP ${patched.status}`) };
  const model = String(c.model ?? "");
  const maker = /dell/i.test(model) ? "Dell" : /hp|hewlett/i.test(model) ? "HP" : /lenovo/i.test(model) ? "Lenovo" : "";
  await repairApi("PATCH", `/repairs/${nt}`, { resources: resourceLinks(maker, nt, model) });
  await enrichFromDell(nt, maker).catch(() => null);
  const thread = String(c.discord_thread_id ?? "");
  if (thread) {
    const suffix = model ? ` · ${model}` : "";
    await discord("PATCH", `/channels/${thread}`, { name: `${nt}${suffix}`.slice(0, 100) }).catch(() => undefined);
  }
  const fresh = await repairApi("GET", `/repairs/${nt}`);
  if (fresh.ok) await refreshRepairPost(fresh.data).catch(() => false);
  return { ok: true, tag: nt };
}

/** Entry point for every human message in a repairs-forum post: open the case if needed, then save any photos. */
export async function handleRepairThreadMessage(msg: RepairMsg): Promise<void> {
  const hasCase = await ensureRepairCase(msg).catch((e) => {
    console.error(`[repairs] ensure case failed: ${e instanceof Error ? e.message.slice(0, 120) : e}`);
    return false;
  });
  if (!hasCase) return;
  if ((msg.attachments ?? []).some(isImg)) await saveRepairPhotos(msg.channel_id, msg.id, msg.attachments ?? []).catch(() => 0);
}
