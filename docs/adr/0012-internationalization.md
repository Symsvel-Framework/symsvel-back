# ADR 0012: English technical output and bilingual native interfaces

**Status: accepted**  
**Date: 2026-11-29**

## Context

SymSvel is an international framework. Technical diagnostics and contribution history should be consistent, while each project retains control of its supported and primary languages.

## Decision

- Use English for framework-owned CLI, tooling and technical diagnostics, and new Git commit messages.
- Ship native English and French UI dictionaries. Resolve an explicit requested language first, then English; do not silently substitute French or the primary project language as a dictionary fallback.
- Preserve configured site and account locales, project overrides, translation ownership and existing inventory/publication mechanisms. Do not rewrite stored custom values or enforce native dictionary parity on third-party modules or project translations.
- Check native dictionary key parity, nonblank values and named placeholders in CI. No new translation engine or runtime dependencies.
- Keep developer, administrator and user documentation audiences separate; bilingual developer documentation and the administrator/user help centers belong to the dedicated documentation workstream.

## Consequences

Projects can remain French or use any supported language. French-only custom keys remain available in French, but need an English translation to serve as a fallback for other languages. Technical output from external programs remains outside framework control. Existing commits are not rewritten.

Implementation is qualified by repository CI and local crash tests under ADR 0010. Full technical-message harmonization and the documentation workstream have separate implementation and validation steps.
