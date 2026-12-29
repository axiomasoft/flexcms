//#region src/theme/default.d.ts
/**
 * Дефолт-тема пакета `@themeply/css` (P2.7): dogfood всей вертикали core→colors→css —
 * доказывает, что naming/резолвер/сериализатор (P1) и шкалы/APCA-гейт (P2.1–P2.2) реально
 * стыкуются. `gen-tokens.mjs` резолвит эту тему, гоняет APCA-гейт (fail-closed) и пишет
 * `dist/tokens.css`. Имена итоговых переменных обязаны 1:1 совпасть с `CSS_CONTRACT`
 * (`../contract.ts`) — сверено вручную при реализации, при расхождении правится этот файл
 * или контракт, НЕ naming engine core (P-D14).
 */
/**
 * Ref-слой: 4 шкалы (light/dark × neutral/accent) под каноничными именами. Только
 * `neutral`/`accent` (светлые) реально referenced из base sys-дерева ниже — `neutralDark`/
 * `accentDark` referenced только из патча темы `dark` (резолвер не эмитит их как отдельные
 * ref-переменные :root, только их финальные значения внутри `[data-theme="dark"]`, P-D13).
 */
declare const palette: import("@themeply/core/authoring").Tokenized<{
  readonly neutral: Record<string, string>;
  readonly neutralDark: Record<string, string>;
  readonly accent: Record<string, string>;
  readonly accentDark: Record<string, string>;
}, "color">;
/**
 * Sys-слой + dark-тема (патч только sys, D3). Маппинг ролей — Radix-семантика (`STEP_ROLES`
 * из `@themeply/colors`): 1/2 фон, 6 бордер, 8 сильный бордер/фокус-solid, 9 solid (seed),
 * 10 hover solid, 11/12 текст (contrast-solved).
 */
declare const defaultTheme: import("@themeply/core/authoring").ThemeDefinition<{
  readonly color: {
    readonly bg: {
      readonly page: import("@themeply/core/authoring").Token<"color">;
      readonly subtle: import("@themeply/core/authoring").Token<"color">;
      readonly elevated: import("@themeply/core/authoring").Token<"color">;
    };
    readonly text: import("@themeply/core/authoring").Token<"color">;
    readonly textMuted: import("@themeply/core/authoring").Token<"color">;
    readonly border: import("@themeply/core/authoring").Token<"color">;
    readonly borderStrong: import("@themeply/core/authoring").Token<"color">;
    readonly action: {
      readonly primary: "#19724d";
      readonly primaryHover: "#146443";
    };
    readonly onPrimary: "oklch(1 0 0)";
    readonly focusRing: "#248359";
    readonly link: import("@themeply/core/authoring").Token<"color">;
    readonly linkHover: import("@themeply/core/authoring").Token<"color">;
    readonly onSuccess: "oklch(1 0 0)";
    readonly onWarning: "oklch(0.2 0 0)";
    readonly onError: "oklch(1 0 0)";
    readonly onInfo: "oklch(1 0 0)";
  };
  readonly font: {
    readonly sans: "system-ui, sans-serif";
    readonly mono: "ui-monospace, monospace";
  };
  readonly text: {
    readonly xs: {
      readonly size: "0.75rem";
      readonly lineHeight: 1.5;
    };
    readonly sm: {
      readonly size: "0.875rem";
      readonly lineHeight: 1.4;
    };
    readonly base: {
      readonly size: "1rem";
      readonly lineHeight: 1.6;
    };
    readonly lg: {
      readonly size: "1.125rem";
      readonly lineHeight: 1.5;
    };
    readonly xl: {
      readonly size: "1.25rem";
      readonly lineHeight: 1.3;
    };
    readonly '2xl': {
      readonly size: "1.5rem";
      readonly lineHeight: 1.25;
    };
    readonly '3xl': {
      readonly size: "1.875rem";
      readonly lineHeight: 1.2;
    };
    readonly '4xl': {
      readonly size: "2.5rem";
      readonly lineHeight: 1.15;
    };
  };
  readonly space: {
    readonly '2xs': "0.25rem";
    readonly xs: "0.5rem";
    readonly sm: "0.75rem";
    readonly md: "1rem";
    readonly lg: "1.5rem";
    readonly xl: "2rem";
    readonly '2xl': "3rem";
    readonly '3xl': "4rem";
  };
  readonly radius: {
    readonly sm: "0.25rem";
    readonly md: "0.5rem";
    readonly lg: "0.75rem";
    readonly full: "999px";
  };
  readonly shadow: {
    readonly sm: "0 1px 3px rgb(0 0 0 / 0.08)";
    readonly md: "0 4px 12px rgb(0 0 0 / 0.10)";
    readonly lg: "0 8px 24px rgb(0 0 0 / 0.12)";
  };
  readonly ease: {
    readonly standard: "ease";
  };
  readonly duration: {
    readonly fast: "150ms";
    readonly base: "250ms";
  };
  readonly gradient: {
    readonly brand: "linear-gradient(135deg, oklch(0.55 0.15 155), oklch(0.65 0.12 200))";
  };
  readonly breakpoint: {
    readonly sm: "640px";
    readonly md: "768px";
    readonly lg: "1024px";
    readonly xl: "1280px";
  };
}, "dark">;
//#endregion
export { defaultTheme, palette };