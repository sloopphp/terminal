# sloopphp/terminal

Writes styled text and tables to a stream. `Output` is the entry point; `Text`, `Style` and `WriteException` are the
rest of the public API. Classes marked `@internal` may change at any time.

## Rules

- Everything `Output` writes goes through `VisibleText` first. Escape sequences come from `Style` only.
- Characters are accepted by listing the kinds that are safe, never by listing the dangerous ones: what `VisibleText` does
  not name comes out in the visible notation.
- No dependency on sloopphp/framework, so that the framework can require this package.
- No arguments, commands, JSON or interactive input here; they belong to the CLI package.

## Working here

- Run `.claude/quality-gate.sh` before committing, with `--with-mutation` when `src/` changed.
- Every class, method and property in `src/` has a PHPDoc with a description, `@param`, `@return` and `@throws`.
  Tests have none, except types PHPStan needs.
- Test methods are named `test` + a sentence in camelCase. No `#[Test]`.
- No `ignoreErrors` or baseline in `phpstan.neon`, no entry in `infection.json5` for a mutant a test could kill.
- Commit messages start with `feat`, `fix`, `docs`, `refactor`, `test`, `chore`, `style` or `ci`.
- Work on a branch and open a pull request; `main` is protected.
