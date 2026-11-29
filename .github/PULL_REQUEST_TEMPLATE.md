## 1. Linked Issue
Closes #[Issue Number] (e.g., Closes #1)

## 2. Description of Changes
- Summarize the key changes implemented in this Pull Request.
- Mention affected modules (e.g., Auth, Rooms, Bookings, Service Orders, Invoices, Housekeeping, Frontend Guest/Staff).

## 3. Type of Change
- [ ] Bug fix
- [ ] New feature
- [ ] Breaking change
- [ ] Documentation update
- [ ] Test / CI improvement

## 4. Verification & Evidence Checklist
- [ ] Code compiles cleanly without PHP syntax or static analysis warnings.
- [ ] Added/updated unit or feature tests covering business logic (`php artisan test`).
- [ ] Unit test line coverage maintained at or above 60%.
- [ ] Playwright API integration tests pass (`npm --prefix tests/Api test`).
- [ ] Changes align with `docs/openapi-spec.yaml` and `PROJECT_CONTEXT.md`.
- [ ] Attached screenshot / CI log of passing automated test suite below (if applicable).

## 5. Peer Review Request
@minhkhangbl06 @Liora-Hyuga @chloe2105 @duypham012 @kiengtong502 @NguyenTrongLe71106
Please review the implementation, test coverage, and API contract alignment.
