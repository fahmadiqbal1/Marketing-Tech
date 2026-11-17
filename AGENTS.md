<!-- graphify:start -->
# Graphify — Code Intelligence

This project uses Graphify (https://github.com/Graphify-Labs/graphify), a lighter-weight
knowledge-graph tool, in place of the previous GitNexus MCP integration (removed 2026-08-19).

**Status: indexed.** `graphify-out/graph.json` was built on 2026-08-21 from 835 files
(9,830 nodes / 14,675 edges). It currently contains deterministic AST extraction;
semantic LLM enrichment can be added when a Graphify-supported API key is available.

## Always Do

- For a genuinely open-ended "how does X work across the codebase" question, invoke `/graphify`
  (it builds the graph on first use, then answers from it) rather than a long manual grep chase.
- Once a graph exists (`graphify-out/graph.json` present), prefer `/graphify query "..."` over
  re-grepping for a question already answerable from the existing graph.
- For a small, targeted lookup (a specific function/class), plain `grep`/`Read` is still faster
  than building or querying a graph — don't reach for Graphify for that.

## Never Do

- NEVER rename symbols with a blind find-and-replace across the repo without checking real usages first.

<!-- graphify:end -->
