# Guest Page Overrides

> **PROJECT:** Copy Paste Hotel
> **Scope:** Public hotel showcase (`index.html`), room discovery (`pages/rooms.html`), booking & payment, invoices, services, and auth screens.

---

## Page-Specific Rules

### Layout & Atmosphere
- **Container Max Width:** `1200px` centered (`padding-inline: clamp(16px, 4vw, 32px)`).
- **Hero (`index.html`):** Compose first screen cleanly at `1280×800` so headline, one clear sentence, and primary CTA sit above the fold with hotel room photography ([`khach-san-da-lat.jpg`](../../frontend/guest/assets/images/khach-san-da-lat.jpg)). Keep text quiet and legible without blurred glass overlays or gradient masks looking washed out.
- **Search Bar:** Elevated white surface (`--color-card`) with warm hairline border (`--color-border`) and `--radius-md` (`10px`) / `--radius-sm` (`6px`) inputs, clear `44px+` touch targets.

### Typography Overrides
- Inherit `Be Vietnam Pro` (headings/nav/buttons) + `Noto Sans` (body/tables/forms).
- Remove tracked uppercase `.eyebrow` badges or render quiet sentence-case context labels.
- Keep `h1` clean without italicized emphasis mid-heading if redesigning via Hallmark Floor (`no italic word inside a roman heading`).

### Functional & Wiring Invariants
- Keep all IDs/selectors relied on by `home.js`, `home-catalog.js`, `guest-app.js`, `guest-reservations.js`, `guest-session.js`, `auth.js`, and `search-validation.js` intact (`#site-header`, `#search-form`, `[data-home-rooms]`, `[data-guest-page]`, `#auth-form`, `#check-in`, `#check-out`, `#guests`, `#room-type`, etc.).
- Keep guest tests (`node --test HotelReservation/frontend/guest/tests/*.test.cjs`) passing `21/21`.
