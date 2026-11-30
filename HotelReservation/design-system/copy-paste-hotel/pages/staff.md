# Staff Page Overrides

> **PROJECT:** Copy Paste Hotel
> **Scope:** Operational console (`index.html`, `bookings.html`, `checkin.html`, `housekeeping.html`, `services.html`, `billing.html`, `reports.html`, `login.html`).

---

## Page-Specific Rules

### Layout & Density
- **Max Width:** `1440px` fluid workspace beside fixed/responsive `#214235` moss-green sidebar (`256px`).
- **Density:** High-clarity operational density (`8px–20px` cell/card padding on a 4px grid). Quiet `#FAF8F5` page background with crisp `#FFFFFF` cards and `1px solid #E2DDD5` hairlines.

### Status & Table Readability
- All monetary columns (VND), booking codes, dates, and KPIs use `font-variant-numeric: tabular-nums`.
- Replace rough Unicode symbols (`☰`, `↻`, `▦`, etc.) with clean 1.5px stroke inline SVG icons (`18px` consistent size).
- Clear semantic status pills (`available`/`paid`/`closed` → success `#1E6B43`; `dirty`/`partially_paid`/`pending` → warning `#A15C18`; `cancelled`/`error` → destructive `#B42318`; `occupied`/`checked_in` → primary `#214235`).

### Functional & Wiring Invariants
- Keep all DOM IDs and selectors used by `main.js`, `bookings.js`, `checkin.js`, `housekeeping.js`, `services.js`, `billing.js`, `reports.js`, and `api.js` intact.
- Never reintroduce any mock mode badges or toggles.
- Keep staff tests (`node --test HotelReservation/frontend/staff/tests/*.test.cjs`) passing `8/8`.
