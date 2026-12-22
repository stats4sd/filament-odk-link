# Part C authorisation before C4

The [target design](../plans/2026-11-27-target-design.md) now defines fourteen abilities. This resolves [C2 question 2](../plans/2026-12-21-part-c-c2-implementation.md#8-open-questions-and-risks) and supersedes the provisional [C3 mappings](../plans/2026-12-21-part-c-c3-implementation.md#91-abilities).

- Form creation, sync and future C4 structure changes use `forms.manage`. Deployment and build downloads retain `forms.deploy`.
- Form and template deletion require `forms.delete` and `templates.delete` respectively. Existing deletion blockers remain in force.
- Archive starts use `owners.archive` at platform scope. C5 will use `appUsers.manage` for app users, form assignments and QR codes.
- Pulls keep `submissions.view` with Change. Operation access follows the operation type.

The reference app still grants by scope and access. Hosts that grant individual abilities need to [update their mappings](../../packages/odk-link-core/UPGRADING.md#part-c-before-c4--five-new-abilities).
