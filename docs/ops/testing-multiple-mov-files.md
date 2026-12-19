# Multiple MOV images in respondent testing

This feature is enabled only for sample accounts on the Railway survey service (`SPMS_RESPONDENT_TESTING=true` and `users.is_demo`). The final/local system keeps its existing single-file planning upload form and rejects the testing batch request format.

On an accepted personal target, open **Record accomplishment and upload MOV**, enter the cumulative actual quantity, then choose several MOV images together. **Add more files** preserves earlier selections; the selected-file list lets users remove an image before submitting. One submission records one accomplishment. The first image keeps the existing private evidence path and the rest are stored in its attachments, so the AI evaluates all files against the same claim.

For an existing output, **Add MOV files to this accomplishment** is visible above the AI findings. It appends to the original evidence, keeps the quantity and existing file identifiers, and triggers analysis of the combined evidence. Previously validated outputs require renewed validation after evidence changes. Submitted/final reports retain their locks. Wait for any active analysis to finish before submitting additional files, to avoid applying findings from an older file set.

The limit is 20 images per accomplishment (including existing ones), 10 MB per image and 32 MB combined. Supported formats remain JPEG, PNG and WebP. Server validation checks the file type and limits independently of the browser. Invalid batches create no output, and a failed database transaction removes only its newly staged files. Existing files, quantities, evidence and final approvals are not rewritten by deployment.
