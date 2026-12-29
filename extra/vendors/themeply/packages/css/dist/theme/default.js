import { defineTheme, defineTokens } from "@themeply/core/authoring";
import { generateScalePair, scaleToTokens } from "@themeply/colors";
//#region src/theme/default.ts
/**
* Дефолт-тема пакета `@themeply/css` (P2.7): dogfood всей вертикали core→colors→css —
* доказывает, что naming/резолвер/сериализатор (P1) и шкалы/APCA-гейт (P2.1–P2.2) реально
* стыкуются. `gen-tokens.mjs` резолвит эту тему, гоняет APCA-гейт (fail-closed) и пишет
* `dist/tokens.css`. Имена итоговых переменных обязаны 1:1 совпасть с `CSS_CONTRACT`
* (`../contract.ts`) — сверено вручную при реализации, при расхождении правится этот файл
* или контракт, НЕ naming engine core (P-D14).
*/
const neutral = generateScalePair("oklch(0.55 0.02 260)");
const accent = generateScalePair("oklch(0.55 0.15 155)");
/**
* Ref-слой: 4 шкалы (light/dark × neutral/accent) под каноничными именами. Только
* `neutral`/`accent` (светлые) реально referenced из base sys-дерева ниже — `neutralDark`/
* `accentDark` referenced только из патча темы `dark` (резолвер не эмитит их как отдельные
* ref-переменные :root, только их финальные значения внутри `[data-theme="dark"]`, P-D13).
*/
const palette = defineTokens("color", {
	neutral: scaleToTokens(neutral.light),
	neutralDark: scaleToTokens(neutral.dark),
	accent: scaleToTokens(accent.light),
	accentDark: scaleToTokens(accent.dark)
});
/**
* Sys-слой + dark-тема (патч только sys, D3). Маппинг ролей — Radix-семантика (`STEP_ROLES`
* из `@themeply/colors`): 1/2 фон, 6 бордер, 8 сильный бордер/фокус-solid, 9 solid (seed),
* 10 hover solid, 11/12 текст (contrast-solved).
*/
const defaultTheme = defineTheme({
	base: {
		color: {
			bg: {
				page: palette.neutral["1"],
				subtle: palette.neutral["2"],
				elevated: palette.neutral["1"]
			},
			text: palette.neutral["12"],
			textMuted: palette.neutral["11"],
			border: palette.neutral["6"],
			borderStrong: palette.neutral["8"],
			action: {
				primary: "#19724d",
				primaryHover: "#146443"
			},
			onPrimary: "oklch(1 0 0)",
			focusRing: "#248359",
			link: palette.accent["11"],
			linkHover: palette.accent["12"],
			onSuccess: "oklch(1 0 0)",
			onWarning: "oklch(0.2 0 0)",
			onError: "oklch(1 0 0)",
			onInfo: "oklch(1 0 0)"
		},
		font: {
			sans: "system-ui, sans-serif",
			mono: "ui-monospace, monospace"
		},
		text: {
			xs: {
				size: "0.75rem",
				lineHeight: 1.5
			},
			sm: {
				size: "0.875rem",
				lineHeight: 1.4
			},
			base: {
				size: "1rem",
				lineHeight: 1.6
			},
			lg: {
				size: "1.125rem",
				lineHeight: 1.5
			},
			xl: {
				size: "1.25rem",
				lineHeight: 1.3
			},
			"2xl": {
				size: "1.5rem",
				lineHeight: 1.25
			},
			"3xl": {
				size: "1.875rem",
				lineHeight: 1.2
			},
			"4xl": {
				size: "2.5rem",
				lineHeight: 1.15
			}
		},
		space: {
			"2xs": "0.25rem",
			xs: "0.5rem",
			sm: "0.75rem",
			md: "1rem",
			lg: "1.5rem",
			xl: "2rem",
			"2xl": "3rem",
			"3xl": "4rem"
		},
		radius: {
			sm: "0.25rem",
			md: "0.5rem",
			lg: "0.75rem",
			full: "999px"
		},
		shadow: {
			sm: "0 1px 3px rgb(0 0 0 / 0.08)",
			md: "0 4px 12px rgb(0 0 0 / 0.10)",
			lg: "0 8px 24px rgb(0 0 0 / 0.12)"
		},
		ease: { standard: "ease" },
		duration: {
			fast: "150ms",
			base: "250ms"
		},
		gradient: { brand: "linear-gradient(135deg, oklch(0.55 0.15 155), oklch(0.65 0.12 200))" },
		breakpoint: {
			sm: "640px",
			md: "768px",
			lg: "1024px",
			xl: "1280px"
		}
	},
	themes: { dark: {
		color: {
			bg: {
				page: palette.neutralDark["1"],
				subtle: palette.neutralDark["2"],
				elevated: palette.neutralDark["3"]
			},
			text: palette.neutralDark["12"],
			textMuted: palette.neutralDark["11"],
			border: palette.neutralDark["6"],
			borderStrong: palette.neutralDark["8"],
			action: {
				primary: "#19724d",
				primaryHover: "#237a53"
			},
			onPrimary: "oklch(1 0 0)",
			focusRing: "oklch(0.680 0.12 155)",
			link: "oklch(0.838 0.127 155)",
			linkHover: palette.accentDark["12"],
			onSuccess: "oklch(1 0 0)",
			onWarning: "oklch(0.2 0 0)",
			onError: "oklch(1 0 0)",
			onInfo: "oklch(1 0 0)"
		},
		shadow: {
			sm: "0 1px 3px rgb(0 0 0 / 0.35)",
			md: "0 4px 12px rgb(0 0 0 / 0.45)",
			lg: "0 8px 24px rgb(0 0 0 / 0.55)"
		}
	} }
});
//#endregion
export { defaultTheme, palette };
