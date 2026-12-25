/** Tool registry for the cheap chat providers: every tool is a loopback call to this process's own agent API (the same endpoints the Devin sessions use). */
type Obj = Record<string, unknown>;

export type ToolCtx = {
  threadId?: string;
  channelId?: string;
  channelName?: string;
  authorTag?: string;
  toolToken: string;
  toolPort: number;
};

type ToolDef = {
  name: string;
  description: string;
  parameters: Obj;
  run: (args: Obj, ctx: ToolCtx) => { method: "GET" | "POST"; path: string; body?: Obj };
};

const s = (description: string) => ({ type: "string", description });
const num = (description: string) => ({ type: "number", description });
const bool = (description: string) => ({ type: "boolean", description });
const obj = (properties: Obj, required: string[] = []): Obj => ({ type: "object", properties, required });

const PART_FIELDS: Obj = {
  partName: s("Part name, e.g. 'CPU fan 1'"),
  partNumber: s("Part number if known"),
  partNumberConfirmed: bool("true only when staff confirmed the part number"),
  status: s("needed|ordered|shipped|delivered|installed|cancelled"),
  vendor: s("Where it was ordered from"),
  priceUsd: num("Price in USD"),
  listingUrl: s("Listing URL"),
  ebayItemId: s("eBay item id"),
  orderRef: s("Order reference"),
  carrier: s("Carrier, e.g. USPS"),
  trackingNumber: s("Tracking number"),
  notes: s("Free-text notes"),
};

export const TOOLS: ToolDef[] = [
  {
    name: "repair_case_get",
    description: "Get the repair case for this thread (or a service tag): status, diagnosis, notes, parts, tracking.",
    parameters: obj({ tag: s("Service tag; omit to use this thread's case") }),
    run: (a, c) => ({ method: "GET", path: `/repair/case?thread=${encodeURIComponent(a.tag ? "" : c.threadId ?? "")}&tag=${encodeURIComponent(String(a.tag ?? ""))}` }),
  },
  {
    name: "repair_note_add",
    description: "Add a diagnosis or troubleshooting note to this thread's repair case.",
    parameters: obj({ body: s("The note text") }, ["body"]),
    run: (a, c) => ({ method: "POST", path: "/repair/note", body: { thread: c.threadId, body: a.body, author: c.authorTag ?? "staff" } }),
  },
  {
    name: "repair_part_add",
    description: "Add a needed/ordered part to this thread's repair case. Use partNumberConfirmed=false unless staff confirmed the number.",
    parameters: obj({ partName: PART_FIELDS.partName, ...PART_FIELDS }, ["partName"]),
    run: (a, c) => ({ method: "POST", path: "/repair/part", body: { ...a, thread: c.threadId } }),
  },
  {
    name: "repair_part_update",
    description: "Update a part on this thread's repair case: ordered/shipped/delivered/installed, tracking, confirmed part number.",
    parameters: obj({ partId: num("The part's #id from the case card"), ...PART_FIELDS }, ["partId"]),
    run: (a, c) => ({ method: "POST", path: "/repair/part/update", body: { ...a, thread: c.threadId } }),
  },
  {
    name: "repair_status_set",
    description: "Set the repair case status, diagnosis summary and/or work flags. WARNING: status 'closed' also sends the unit to #intake with its photos and repair history for listing; pass skipIntake=true to prevent that.",
    parameters: obj({
      status: s("diagnosing|waiting_on_parts|parts_ordered|ready_to_return|closed"),
      summary: s("Diagnosis summary"),
      flags: { type: "array", items: { type: "string" }, description: "Work flags, REPLACES the whole set: needs_cloned, needs_unenrolled, needs_drivers, needs_firmware" },
      highlights: { type: "array", items: { type: "string" }, description: "Buyer-facing facts for the listing when closing, e.g. 'brand new SSD'" },
      skipIntake: bool("true to close without sending to intake"),
    }),
    run: (a, c) => ({ method: "POST", path: "/repair/status", body: { ...a, thread: c.threadId, by: c.authorTag ?? "staff" } }),
  },
  {
    name: "repair_retag",
    description: "Correct a misread service tag on this thread's repair case. Retags the case, rebuilds the manufacturer support links and renames the post.",
    parameters: obj({ newTag: s("The correct service tag") }, ["newTag"]),
    run: (a, c) => ({ method: "POST", path: "/repair/retag", body: { thread: c.threadId, newTag: a.newTag } }),
  },
  {
    name: "repair_list",
    description: "List repair cases, optionally filtered by status.",
    parameters: obj({ status: s("diagnosing|waiting_on_parts|parts_ordered|ready_to_return|closed") }),
    run: (a) => ({ method: "GET", path: `/repair/list${a.status ? `?status=${encodeURIComponent(String(a.status))}` : ""}` }),
  },
  {
    name: "repair_open",
    description: "Open a new repair case for a service tag and create its forum post.",
    parameters: obj({ tag: s("Service tag"), model: s("Model, e.g. 'Dell Latitude 3420'") }, ["tag"]),
    run: (a, c) => ({ method: "POST", path: "/repair/open", body: { tag: a.tag, model: a.model ?? "", requestedBy: c.authorTag ?? "staff" } }),
  },
  {
    name: "parts_search",
    description: "Search LIVE eBay listings for a part number or keywords, sorted by ascending price (before shipping). Returns title, price, shipping, condition, seller and url. Use for pricing replacement parts.",
    parameters: obj({ q: s("Search query, ideally the exact part number"), limit: num("How many results, default 10, max 25") }, ["q"]),
    run: (a) => ({ method: "GET", path: `/parts/search?q=${encodeURIComponent(String(a.q))}&limit=${Math.min(25, Number(a.limit) || 10)}` }),
  },
  {
    name: "units_search",
    description: "Search our own inventory units by title keywords, category or status.",
    parameters: obj({
      q: s("Keywords"),
      category: s("Category filter"),
      status: s("Status filter"),
      availableOnly: bool("Only units with stock"),
      limit: num("Max results, default 10"),
    }),
    run: (a) => ({
      method: "GET",
      path: `/units/search?q=${encodeURIComponent(String(a.q ?? ""))}&category=${encodeURIComponent(String(a.category ?? ""))}&status=${encodeURIComponent(String(a.status ?? ""))}&availableOnly=${a.availableOnly ? "true" : ""}&limit=${Math.min(25, Number(a.limit) || 10)}`,
    }),
  },
  {
    name: "category_map_list",
    description: "List the eBay category id to web-store category mappings.",
    parameters: obj({}),
    run: () => ({ method: "GET", path: "/category-map" }),
  },
  {
    name: "category_map_set",
    description: "Map an eBay category id to a web-store category. Only when units clearly fit; otherwise escalate instead.",
    parameters: obj({ ebayCategoryId: s("eBay category id, digits"), category: s("Components|Laptops|Printer Supplies"), reason: s("Why") }, ["ebayCategoryId", "category"]),
    run: (a) => ({ method: "POST", path: "/category-map", body: { ebayCategoryId: a.ebayCategoryId, category: a.category, reason: a.reason ?? "" } }),
  },
  {
    name: "escalate",
    description: "Alert staff in #agent-alerts when something needs a human decision. Use when unsure, when money or inventory writes beyond repairs are involved, or when you cannot do what was asked.",
    parameters: obj({ summary: s("What needs a human and why"), urgency: s("low|normal|high") }, ["summary"]),
    run: (a) => ({ method: "POST", path: "/escalate", body: { summary: a.summary, urgency: a.urgency ?? "normal" } }),
  },
];

export function toolDefinitions(): unknown[] {
  return TOOLS.map((t) => ({ type: "function", function: { name: t.name, description: t.description, parameters: t.parameters } }));
}

export async function executeTool(name: string, args: Obj, ctx: ToolCtx): Promise<string> {
  const tool = TOOLS.find((t) => t.name === name);
  if (!tool) return JSON.stringify({ ok: false, error: `unknown tool ${name}` });
  try {
    const call = tool.run(args, ctx);
    const r = await fetch(`http://127.0.0.1:${ctx.toolPort}${call.path}`, {
      method: call.method,
      headers: { Authorization: `Bearer ${ctx.toolToken}`, "Content-Type": "application/json" },
      body: call.body ? JSON.stringify(call.body) : undefined,
      signal: AbortSignal.timeout(45_000),
    });
    const text = await r.text();
    return text.slice(0, 6000) || JSON.stringify({ ok: r.ok, status: r.status });
  } catch (e) {
    return JSON.stringify({ ok: false, error: e instanceof Error ? e.message.slice(0, 200) : String(e) });
  }
}
