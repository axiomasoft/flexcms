//#region src/contract.ts
/**
* Machine-readable CSS custom-property contract of `@themeply/css` — the set of `sys`-layer
* variables the package's own CSS consumes (with literal fallbacks). Input for the
* token-coverage linter in `themeply check` (P4).
*/
const CSS_CONTRACT = [
	{
		varName: "--color-focus-ring",
		fallback: "currentColor",
		usedBy: ["reset", "components"]
	},
	{
		varName: "--font-sans",
		fallback: "system-ui, sans-serif",
		usedBy: ["base"]
	},
	{
		varName: "--font-mono",
		fallback: "ui-monospace, monospace",
		usedBy: ["base"]
	},
	{
		varName: "--color-text",
		fallback: "oklch(0.25 0.01 260)",
		usedBy: ["base", "blueprints"]
	},
	{
		varName: "--color-bg-page",
		fallback: "oklch(0.99 0.002 260)",
		usedBy: ["base"]
	},
	{
		varName: "--color-link",
		fallback: "oklch(0.45 0.15 260)",
		usedBy: ["base", "components"]
	},
	{
		varName: "--color-link-hover",
		fallback: "oklch(0.4 0.17 260)",
		usedBy: ["base", "blueprints"]
	},
	{
		varName: "--color-border",
		fallback: "oklch(0.85 0.01 260)",
		usedBy: [
			"base",
			"blueprints",
			"components"
		]
	},
	{
		varName: "--text-base",
		fallback: "1rem",
		usedBy: ["base"]
	},
	{
		varName: "--text-base--line-height",
		fallback: "1.6",
		usedBy: ["base"]
	},
	{
		varName: "--text-sm",
		fallback: "0.875rem",
		usedBy: ["base", "components"]
	},
	{
		varName: "--text-sm--line-height",
		fallback: "1.4",
		usedBy: ["base", "components"]
	},
	{
		varName: "--text-lg",
		fallback: "1.125rem",
		usedBy: ["base"]
	},
	{
		varName: "--text-lg--line-height",
		fallback: "1.5",
		usedBy: ["base"]
	},
	{
		varName: "--text-xl",
		fallback: "1.25rem",
		usedBy: ["base"]
	},
	{
		varName: "--text-xl--line-height",
		fallback: "1.3",
		usedBy: ["base"]
	},
	{
		varName: "--text-2xl",
		fallback: "1.5rem",
		usedBy: ["base"]
	},
	{
		varName: "--text-2xl--line-height",
		fallback: "1.25",
		usedBy: ["base"]
	},
	{
		varName: "--text-3xl",
		fallback: "1.875rem",
		usedBy: ["base"]
	},
	{
		varName: "--text-3xl--line-height",
		fallback: "1.2",
		usedBy: ["base"]
	},
	{
		varName: "--text-4xl",
		fallback: "2.5rem",
		usedBy: ["base"]
	},
	{
		varName: "--text-4xl--line-height",
		fallback: "1.15",
		usedBy: ["base"]
	},
	{
		varName: "--spacing-sm",
		fallback: "0.75rem",
		usedBy: ["composition", "blueprints"]
	},
	{
		varName: "--spacing-md",
		fallback: "1rem",
		usedBy: ["composition", "blueprints"]
	},
	{
		varName: "--spacing-xs",
		fallback: "0.5rem",
		usedBy: ["blueprints"]
	},
	{
		varName: "--spacing-lg",
		fallback: "1.5rem",
		usedBy: ["blueprints", "components"]
	},
	{
		varName: "--spacing-xl",
		fallback: "2rem",
		usedBy: ["blueprints"]
	},
	{
		varName: "--spacing-2xl",
		fallback: "3rem",
		usedBy: ["blueprints"]
	},
	{
		varName: "--color-bg-elevated",
		fallback: "oklch(1 0 0)",
		usedBy: ["blueprints", "components"]
	},
	{
		varName: "--color-bg-subtle",
		fallback: "oklch(0.96 0.003 260)",
		usedBy: ["blueprints", "components"]
	},
	{
		varName: "--color-text-muted",
		fallback: "oklch(0.5 0.01 260)",
		usedBy: [
			"blueprints",
			"components",
			"utilities"
		]
	},
	{
		varName: "--radius-lg",
		fallback: "0.75rem",
		usedBy: ["blueprints", "components"]
	},
	{
		varName: "--shadow-lg",
		fallback: "0 8px 24px rgb(0 0 0 / 0.12)",
		usedBy: ["blueprints"]
	},
	{
		varName: "--color-action-primary",
		fallback: "oklch(0.55 0.15 155)",
		usedBy: ["components"]
	},
	{
		varName: "--color-action-primary-hover",
		fallback: "oklch(0.51 0.15 155)",
		usedBy: ["components"]
	},
	{
		varName: "--color-on-primary",
		fallback: "oklch(0.99 0 0)",
		usedBy: ["components"]
	},
	{
		varName: "--radius-md",
		fallback: "0.5rem",
		usedBy: ["components"]
	},
	{
		varName: "--duration-fast",
		fallback: "150ms",
		usedBy: ["components"]
	},
	{
		varName: "--ease-standard",
		fallback: "ease",
		usedBy: ["components"]
	},
	{
		varName: "--radius-full",
		fallback: "999px",
		usedBy: ["components"]
	},
	{
		varName: "--shadow-sm",
		fallback: "0 1px 3px rgb(0 0 0 / 0.08)",
		usedBy: ["components"]
	},
	{
		varName: "--gradient-brand",
		fallback: "linear-gradient(135deg, oklch(0.55 0.15 155), oklch(0.65 0.12 200))",
		usedBy: ["components"]
	}
];
/** Порядок каскада Themeply (P-D20) — то же перечисление, что и в `layers.css`. */
const THEMEPLY_LAYERS = [
	"themeply.tokens",
	"themeply.reset",
	"themeply.base",
	"themeply.composition",
	"themeply.blueprints",
	"themeply.components",
	"themeply.utilities"
];
//#endregion
export { CSS_CONTRACT, THEMEPLY_LAYERS };
