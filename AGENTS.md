<!-- graphify:start -->
# Graphify — Code Intelligence

This project uses Graphify (https://github.com/Graphify-Labs/graphify), a lighter-weight
knowledge-graph tool, in place of the previous GitNexus MCP integration (removed 2026-08-19).

**Status: not yet indexed.** No `graphify-out/graph.json` exists in this repo — the first
`/graphify` invocation will run the full extraction pipeline (dispatches parallel subagents for
semantic extraction across the codebase; a real time/token cost, not instant). Deliberately not
pre-built speculatively as part of the GitNexus→Graphify swap (2026-08-19) — build it lazily the
first time a session actually needs deep cross-file codebase Q&A, matching the skill's own
on-demand design, rather than spending that cost up front for a benefit no one has asked for yet.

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
