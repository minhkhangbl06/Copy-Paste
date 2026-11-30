# Design System Master File

> **LOGIC:** When building or redesigning any page in Copy Paste Hotel, check `pages/guest.md` or `pages/staff.md` first.
> If a rule exists there, it overrides this Master file. Otherwise, follow these global tokens and standards.

---

**Project:** Copy Paste Hotel
**Palette:** #1 Rêu trầm & Kem ấm (Moss & Warm Ivory)
**Typography:** `Be Vietnam Pro` (headings/UI) + `Noto Sans` (body)
**Token files:** `tokens.json` (W3C Design Tokens), `tokens.css` (`:root` CSS variables)

---

## Global Rules

### Color Palette

| Role | Hex | CSS Variable | Notes |
|------|-----|--------------|-------|
| Primary | `#214235` | `--color-primary` | Deep moss green — primary CTAs, Staff sidebar, active states |
| Primary Hover | `#183127` | `--color-primary-hover` | Hover state for primary buttons |
| On Primary | `#FFFFFF` | `--color-on-primary` | Contrast >= 11:1 on `#214235` |
| Secondary | `#3D6353` | `--color-secondary` | Muted sage-pine for secondary accents |
| On Secondary | `#FFFFFF` | `--color-on-secondary` | High-contrast white |
| Accent / Highlight | `#B46927` | `--color-accent` | Warm amber/cedar — badges, key highlights, billing prompts |
| On Accent | `#FFFFFF` | `--color-on-accent` | Contrast >= 4.5:1 for solid accent buttons |
| Accent Soft | `#F5EAD9` | `--color-accent-soft` | Subtle badge/banner tint |
| Accent Text | `#7D4412` | `--color-accent-text` | Accessible text on soft accent surfaces |
| Background | `#FAF8F5` | `--color-background` | Warm ivory paper canvas |
| Foreground | `#1F2421` | `--color-foreground` | Charcoal ink primary text |
| Card / Surface | `#FFFFFF` | `--color-card` | Elevated card & table container surface |
| Card Foreground | `#1F2421` | `--color-card-foreground` | Primary text inside cards |
| Muted Surface | `#F1EDE6` | `--color-muted` | Subtle section tint, table headers, input backgrounds |
| Muted Foreground | `#5C635E` | `--color-muted-foreground` | Secondary copy, metadata, captions (>= 4.5:1 on ivory/white) |
| Border | `#E2DDD5` | `--color-border` | Quiet warm hairline divider |
| Border Strong | `#CBC4B8` | `--color-border-strong` | Input borders & interactive boundaries |
| Success | `#1E6B43` | `--color-success` | Confirmed, available, paid status |
| Warning | `#A15C18` | `--color-warning` | Dirty room, pending deposit, partial payment |
| Destructive | `#B42318` | `--color-destructive` | Cancel action, validation errors, connection failure |
| On Destructive | `#FFFFFF` | `--color-on-destructive` | High-contrast white |
| Focus Ring | `#214235` | `--color-ring` | Visible `:focus-visible` outline (`2px` solid, `2px` offset) |

### Typography

- **Heading & UI Display Font:** `Be Vietnam Pro` (weights `500`, `600`, `700`)
- **Body & Table Font:** `Noto Sans` (weights `400`, `500`, `600`, `700`)
- **Google Fonts:**
```css
@import url('https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:wght@500;600;700&family=Noto+Sans:wght@400;500;600;700&display=swap');
```
- **Scale & Discipline:**
  - Body text minimum `15px–16px` (`line-height: 1.55–1.65`), captions minimum `12px–13px`.
  - Use **sentence case** for labels, table heads, tags, and navigation links — avoid tiny tracked all-caps `.eyebrow` labels (`letter-spacing: 0.16em`).
  - Use `font-variant-numeric: tabular-nums` on all prices, VND totals, room numbers, dates, and KPI figures.

### Spacing & Radius (4px Grid)

| Token | Value | Usage |
|-------|-------|-------|
| `--space-1` | `4px` | Micro icon/badge gaps |
| `--space-2` | `8px` | Inline item gaps |
| `--space-3` | `12px` | Input vertical padding, dense cell spacing |
| `--space-4` | `16px` | Standard panel/gap padding |
| `--space-5` | `24px` | Card padding & grid gaps |
| `--space-6` | `32px` | Section padding & container edges |
| `--space-7` | `48px` | Major section rhythm |
| `--space-8` | `64px` | Editorial section breathing room |
| `--radius-sm` | `6px` | Badges, buttons, compact controls |
| `--radius-md` | `10px` | Cards, panels, dropdowns |
| `--radius-lg` | `14px` | Feature containers, dialogs |

### Shadows

- `--shadow-sm`: `0 1px 2px rgba(31, 36, 33, 0.05)`
- `--shadow-md`: `0 6px 18px rgba(31, 36, 33, 0.06)`
- `--shadow-lg`: `0 14px 32px rgba(31, 36, 33, 0.10)`

---

## Component & Motion Rules (Anti-AI-Slop Floor)

- **No AI Slop Visuals:** No purple/blue gradients, no neon glows, no floating glossy blobs, no gradient text, no decorative status dots, no emojis as UI icons (use consistent 1.5px stroke inline SVG icons).
- **No Unbounded Transitions:** Never use `transition: all`. Explicitly transition `background-color`, `border-color`, `color`, `box-shadow`, `opacity`, or `transform` (`150ms–220ms cubic-bezier(0.22, 1, 0.36, 1)`), with `prefers-reduced-motion: reduce` support.
- **No Layout Breakage:** Use `overflow-x: clip` (never `100vw`), `minmax(0, 1fr)` grid tracks, and visible `:focus-visible` states on every interactive element.
- **No Wiring Drift:** Preserve every existing DOM `id`, `name`, form attribute, `data-*` attribute, route, and JS event hook across both Guest and Staff pages.
