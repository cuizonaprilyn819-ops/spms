# IPCR school PDF layout

IPCR PDF downloads use the same legal-landscape layout for preview and approved exports, based on the supplied `IPCR(format).pdf`. The template uses installed Arial on Windows and Helvetica when Arial is unavailable.

IPCR Word downloads use editable legal-landscape tables and Arial, using the same reference layout and report data. Longer entries can expand rows or continue to additional pages.

The template includes the commitment statement, signature blocks, rating scale, target columns, rating summary, development comments and legend. Rows expand with the content. A draft with no MOV omits the appendix. The inventory starts on a new page when evidence exists or the report is approved.

- Employee identity and position come from the report employee, including when another person prepared it.
- Reviewer identity uses the assigned reviewer, then the configured office reviewer, with a Planning Officer fallback for older records. Names identify designated people; blank signature dates do not imply completed review.
- Approver identity uses the recorded approver, falling back to the parent office's designated head. Approval date uses the report's saved approval timestamp only.
- Section labels use saved category and weight metadata. Targets without a recorded classification appear directly in the table, without an invented heading. Section percentages sum recorded target weights when the source heading omits a percentage.
- Final average uses the saved report average. An approved plan without a stored average uses the same complete weighted score as HR. The adjectival label follows the evaluation scale. Incomplete scores remain blank.
- The MOV page lists recorded employee-owned evidence filenames and descriptions. Supported images from authorized target submissions can be embedded. Access to originals continues through the authenticated MOV workflow.

Verify with the focused `IpcrSchoolPdfTest`, existing `ReportGenerationTest` and `ReportTargetWordingTest` against the disposable test database. Optional `SPMS_PDF_QA_OUTPUT` saves the synthetic test PDF to a chosen local QA path for rendering and visual inspection.
