"""Build clearly labeled synthetic planning sources and the respondent guide."""

import argparse
import re
from pathlib import Path
from xml.sax.saxutils import escape

from reportlab.lib import colors
from reportlab.lib.styles import ParagraphStyle, getSampleStyleSheet
from reportlab.lib.units import inch
from reportlab.platypus import PageBreak, Paragraph, SimpleDocTemplate


def build_pdf(path, paragraphs):
    styles = getSampleStyleSheet()
    styles.add(ParagraphStyle(name="Body", fontName="Helvetica", fontSize=10, leading=14, spaceAfter=6))
    styles["Title"].fontSize = 20
    styles["Title"].leading = 25
    styles["Title"].textColor = colors.HexColor("#1E2A4A")
    styles["Heading2"].textColor = colors.HexColor("#34508E")
    styles["Heading2"].spaceBefore = 12
    styles["Heading2"].spaceAfter = 10
    story = []
    for style, text in paragraphs:
        if style == "PageBreak":
            story.append(PageBreak())
            continue
        markup = re.sub(r"\*\*(.+?)\*\*", r"<b>\1</b>", escape(text)).replace("`", "")
        story.append(Paragraph(markup, styles[style]))
    document = SimpleDocTemplate(str(path), pagesize=(8.5 * inch, 11 * inch),
                                 leftMargin=0.75 * inch, rightMargin=0.75 * inch,
                                 topMargin=0.7 * inch, bottomMargin=0.7 * inch)

    def footer(canvas, doc):
        canvas.saveState()
        canvas.setFont("Helvetica", 8)
        canvas.setFillColor(colors.HexColor("#53627A"))
        canvas.drawString(0.75 * inch, 0.4 * inch, "SPMS respondent testing | Synthetic training material")
        canvas.drawRightString(7.75 * inch, 0.4 * inch, str(doc.page))
        canvas.restoreState()

    document.build(story, onFirstPage=footer, onLaterPages=footer)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--output", type=Path, default=Path("tmp/respondent-ready"))
    parser.add_argument("--year", type=int, default=2027)
    args = parser.parse_args()
    args.output.mkdir(parents=True, exist_ok=True)
    period = f"January-June {args.year}"
    source = [
        ("Title", "Sample Respondent Planning Targets"),
        ("Heading2", "SAMPLE - FOR SYSTEM TESTING ONLY"),
        ("Body", f"Evaluation period: {period}. This synthetic plan contains no institutional approval, actual accomplishment or performance rating."),
        ("Heading2", "Campus source commitments"),
        ("Body", f"1. SAMPLE Deliver sample training sessions. Complete 4 sessions with dated supporting records by June 30, {args.year}. Weight 40%."),
        ("Body", f"2. SAMPLE Process sample service requests. Complete 12 requests with dated supporting records by June 30, {args.year}. Weight 30%."),
        ("Body", f"3. SAMPLE Prepare sample monitoring reports. Complete 2 reports with dated supporting records by June 30, {args.year}. Weight 30%."),
        ("Heading2", "Office commitments"),
        ("Body", "Division DPCR: 4 sessions, 10 requests and 2 reports. Unit UPCR: 3 sessions and 1 report. HR UPCR: 1 orientation session and 8 requests. Planning UPCR: 1 report."),
        ("Heading2", "Personal IPCR allocations"),
        ("Body", "Employee: conduct 2 sample training sessions and prepare attendance records."),
        ("Body", "Unit Head: coordinate 1 separate session and prepare 1 unit monitoring report."),
        ("Body", "HR: facilitate 1 employee orientation session and process 8 personnel requests."),
        ("Body", "Planning Officer: consolidate 1 campus monitoring report."),
        ("Body", "Division Head: resolve 2 separate division service requests."),
        ("Body", "Campus Director: resolve 2 separate campus service requests directly under the Campus OPCR."),
        ("Heading2", "Evidence and counting"),
        ("Body", "Each session, request or report must have a distinct reference and dated supporting evidence. Count each non-overlapping output once. Validated personal outputs roll up through their linked office commitments. The sample setup supplies drafts, not accomplished outputs or ratings."),
    ]
    build_pdf(args.output / "SAMPLE-Respondent-Planning-Targets.pdf", source)
    build_pdf(args.output / "SAMPLE-Simulated-Planning-Approval.pdf", [
        ("Title", "Simulated Planning Approval"),
        ("Heading2", "SAMPLE - FOR SYSTEM TESTING ONLY"),
        ("Body", f"This document exists solely to initialize synthetic organizational commitments for respondent testing in {period}. It is not an institutional authorization or a signed approval."),
        ("Body", "Simulated PMT reviewer: SIMULATED PMT - system testing only."),
        ("Body", "Simulated university approver: SIMULATED approver - system testing only."),
        ("Body", "Scope: sample Campus OPCR, Division DPCR and Unit, HR and Planning UPCRs. The setup records the date it initializes these simulated fixtures in planning history."),
        ("Body", "Six personal IPCRs remain drafts for respondents to review, agree to and submit. Respondents and assigned reviewers perform the actual testing actions. No MOV, validated accomplishment, AI finding or performance rating is supplied by this simulated approval."),
        ("Body", "No signature is asserted. All names, relationships, quantities and planning decisions in this scenario are synthetic training fixtures."),
    ])
    guide = Path(__file__).resolve().parents[1] / "docs/ops/respondent-testing.md"
    paragraphs = []
    role_pages = {"Administrator", "Planning Officer", "Campus Director", "Division Head", "Unit Head", "HR", "Employee", "MOV, review and monitoring checks"}
    for block in re.split(r"\n\s*\n", guide.read_text(encoding="utf-8").strip()):
        if block.startswith("# "):
            paragraphs.append(("Title", block[2:]))
        elif block.startswith("## "):
            title = block[3:].strip()
            if title in role_pages:
                paragraphs.append(("PageBreak", ""))
            paragraphs.append(("Heading2", title))
        else:
            for line in block.splitlines():
                paragraphs.append(("Body", line.strip()))
    build_pdf(args.output / "SPMS-Respondent-Testing-Guide.pdf", paragraphs)
    print("Built the sample planning PDF, simulated approval PDF and respondent testing guide.")


if __name__ == "__main__":
    main()
