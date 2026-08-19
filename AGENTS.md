<!-- graphify:start -->
# Graphify — Code Intelligence

This project uses Graphify (https://github.com/Graphify-Labs/graphify), a lighter-weight
knowledge-graph tool, in place of the previous GitNexus MCP integration (removed 2026-08-19).

## Always Do

- Before editing an unfamiliar symbol, use the `graphify` skill (`/graphify`) to pull up its
  place in the codebase graph — callers, related files, prior context — rather than editing blind.
- Prefer the graph over grepping when exploring an unfamiliar area or tracing how something is used.

## Never Do

- NEVER rename symbols with a blind find-and-replace across the repo without checking real usages first.

<!-- graphify:end -->
