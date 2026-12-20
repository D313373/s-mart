import { defineConnection } from "@grok/agent-sdk/connections";

/**
 * S-Mart coordination MCP (Streamable HTTP).
 * Bearer from SMART_MCP_TOKEN — never log the value.
 * optional: skip the turn failure when the token is missing locally.
 */
export default defineConnection({
  url: "https://mcp.api.example.com/index.php",
  headers: {
    Authorization: "Bearer ${SMART_MCP_TOKEN}",
    Accept: "application/json",
    "Content-Type": "application/json",
  },
  advertiseTools: true,
  optional: true,
});
