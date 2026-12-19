# Respondent role process

The dashboard starts with **My process**. Respondent accounts (`users.is_demo`) see the role process, permitted functions and personal next action instead of the legacy statistics dashboard. Ordinary accounts get the same guide, with existing statistics under **Progress, totals and activity**. Permissions and stored records are unchanged.

| Role | Work to test |
| --- | --- |
| Admin | Check accounts/roles, offices/reviewers, evaluation period and readiness. Then monitor the available commitments. |
| Planning Officer | Upload → Analyze with AI → review/edit target and recipient quantities on the document page → Assign → Next target → monitor progress. Assign approves commitments. |
| Employee | Open personal targets → accept once → record actual cumulative accomplishment and MOV → review AI findings → correct quantity/add evidence if needed → prepare IPCR → submit for final performance review. |
| Unit Head | Complete the personal process; inspect unit commitments and progress; carry out reviews explicitly assigned to this account. |
| Division Head | Complete the personal process; inspect division/unit commitments and progress; validate evidence and carry out final reviews where assigned. |
| Campus Director | Complete the personal process; inspect campus commitments and progress; review assigned reports using existing permissions. |
| HR | Complete the personal process; maintain authorized personnel records and inspect personnel ratings. |

Review links come from open-period plans whose `reviewer_id` is the signed-in user. A role name alone never creates a review assignment. Opening a guide does not accept targets, approve a plan, submit a report, or change data. AI evidence analysis does not provide final performance approval.

The personal next-action panel selects only the owner's IPCR plan in an open evaluation period. It explains missing targets, pending commitment approval, acceptance, accomplishment/MOV and submitted report status. Older periods remain accessible in **Previous evaluation periods** on the targets page. No periods are reopened and no plans are backfilled.

The upload form is visible first in the Planning Officer's target page. Manual entry is an alternative. Manual plan creation and proposals are collapsed under **Advanced tools**; reporting structure/readiness is under **Advanced setup**. Respondent navigation keeps supplementary legacy pages in **More records & tools**, preserving their existing access.

For testing the handoff, start with Planning Officer, then use the assigned Employee or Head account, then the actual named reviewer. The current sample reviewer may be Division Head; do not assume that every employee is reviewed by Unit Head. Old document assignments that remain draft still require the existing explicit one-time approval action on the source document.
