//#region src/contract.d.ts
/** Один потребляемый sys-var: имя, литеральный fallback, модули-потребители. */
interface CssContractEntry {
  readonly varName: `--${string}`;
  readonly fallback: string;
  readonly usedBy: readonly string[];
}
/**
 * Machine-readable CSS custom-property contract of `@themeply/css` — the set of `sys`-layer
 * variables the package's own CSS consumes (with literal fallbacks). Input for the
 * token-coverage linter in `themeply check` (P4).
 */
declare const CSS_CONTRACT: readonly CssContractEntry[];
/** Порядок каскада Themeply (P-D20) — то же перечисление, что и в `layers.css`. */
declare const THEMEPLY_LAYERS: readonly ["themeply.tokens", "themeply.reset", "themeply.base", "themeply.composition", "themeply.blueprints", "themeply.components", "themeply.utilities"];
//#endregion
export { CSS_CONTRACT, CssContractEntry, THEMEPLY_LAYERS };