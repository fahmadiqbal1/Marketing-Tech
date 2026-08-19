# ADR-0005: Canonical Skills Architecture

**Status:** Accepted (2026-08-19) — implementation in progress (Gate 5)
**Related:** `App\Services\Skills\SkillExecutorService` (retired 2026-08-19), `database/seeders/AgentSkillsSeeder.php`; readiness register G5-1..G5-5

## Context

This codebase had two unconnected systems both called "skills":

1. **Executable** (`SkillExecutorService` / `skills_registry` / `App\Skills\*` classes) — typed classes with input-schema validation, resolved by name and executed as `skill_exec` workflow tasks. Investigated 2026-08-19 and found to have **zero production callers**: its only producer, `WorkflowDispatcher::dispatch()`, is itself never called anywhere in the codebase — the live workflow entrypoint (`AgentOrchestrator::dispatchWorkflow()`) hardcodes every task as `agent_run` and never reaches the planner that would emit a `skill_exec` task.
2. **Prose/RAG** (`AgentSkillsSeeder`'s manifests — procedures, rubrics, frameworks per agent type, embedded into `memory_embeddings` and retrieved via `ContextAssembler` into the system prompt) — this is the system actually in use. It also had a real bug (fixed 2026-08-19): the primary vector-retrieval path had no category filter, so once memory warmed up past ~3 hits, an agent's "operating manual" competed purely on textual similarity against the tenant's entire memory store rather than being reliably scoped to its own category.

Presented with the choice of retiring the orphaned executable path, wiring it up, or deleting it outright, **the owner chose to retire it** (2026-08-19): leave the code in place (cheap to revive if a concrete need emerges), make the latent NOT-NULL crash risk in `syncRegistry()` safe, document clearly at every entry point why it's unreachable, and do not schedule `skills:sync`. This ADR records that decision and defines what "skills" means going forward on top of the *retained* system.

The gate plan's further requirement — a skill with a stable ID/version, explicit trigger conditions, an output schema, a validation rubric, and an eval dataset that proves it beats a no-skill baseline — is new work on top of the prose/RAG system, not a reason to revisit the retirement decision.

## Decision

1. The canonical skills architecture is: **versioned declarative skills, retrieved and applied by agents**, built on the prose/RAG system that already works, not the retired executable one.
2. Each skill gets a formal shape (whether stored as structured `knowledge_base` metadata, a dedicated `skills` table, or YAML/JSON alongside the manifest text — a decision for the implementation ADR-follow-up, not fixed here) carrying: stable ID + version, compatible agent types, trigger conditions, required context, instructions, allowed tools, an output schema, a validation rubric, safety requirements, and an evaluation dataset.
3. Every agent run records a selection trace: eligible skills → selected skill(s) + version → retrieved sources → tools used → validation evidence → final result. This is what turns "a skill was inserted into the prompt" into "a skill was selected, executed, and evaluated" — the distinction the gate plan is drawing.
4. The category-scoping fix already shipped (2026-08-19) is necessary but not sufficient for this: `getRagCategories()`'s fallback that searches all categories when fewer than 3 vector hits come back should be revisited once real trigger-condition matching exists, since trigger conditions are a stronger, more explicit selection mechanism than similarity-ranked retrieval alone.
5. `RunManifest` (already captures model/prompt-hash/tool-set-hash per run) gets populated with the actual context sources used, including which skill(s) were selected — closing the gap between "we can prove what model ran" and "we can prove what guidance it followed."
6. Repeated safety/rubric text duplicated across `config/agents.php`'s static prompts and `AgentSkillsSeeder`'s manifests (the class of bug that produced the Instagram-hashtag-count conflict, fixed 2026-08-19) is consolidated: one shared, versioned prefix that both the static prompt and the retrieved manifest reference, rather than two independently-maintained copies of the same fact.
7. Deterministic requirements (character limits, hashtag counts, platform-specific hard constraints) are validated in code, not left to the LLM to self-enforce from prose guidance. Subjective quality (voice, hook strength, brand fit) is evaluated via an LLM judge plus human-reviewed samples — the gate plan's distinction between what code can check mechanically and what needs judgment.

## Consequences

- This does not require reviving or building a third skills system — it's formalization and instrumentation of the one already in production use.
- Building a real eval dataset (positive/negative/adversarial cases per skill) is genuinely new work with no existing scaffolding — likely the largest single piece of this gate.
- The selection-trace requirement touches `BaseAgent::buildInitialMessages()` (where RAG retrieval happens) and `RunManifest::capture()` — both already-identified integration points, not new subsystems.
- If a genuine need for *executable* skills (code that does something beyond generating text — image processing, structured extraction with hard validation) emerges later, the retired `SkillExecutorService` path is the natural place to revive, per its own documentation — this ADR doesn't preclude that, it just states that nothing today requires it.
- Acceptance: every agent capability maps to at least one formally-defined skill; every skill has eval cases; selected skills are visible in traces; measured skill-enabled performance exceeds the no-skill baseline on the eval set — not merely "the prompt mentions the manifest."
