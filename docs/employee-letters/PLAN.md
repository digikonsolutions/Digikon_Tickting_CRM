# Appointment letters and employment contracts: production plan and task tracker

Date: 28 November 2026. **Status: a first draft version is built for local testing (below). The rest is a proposal.**

The letter wording is a draft written for design purposes. A qualified lawyer or HR professional must review it before it is used for any real person.

## 0. Built so far (first version, local testing only)

On an employee's profile, the **Letters** tab lists missing details, saves job, salary, roles and responsibilities, terms, signatory and company fields, previews the PDF, and downloads PDF or Word.

Updated 28 November: downloads are **finished documents**, with no draft watermark or placeholders (your instruction). The standard wording still has not had a legal review. Optional company details (phone, HR email, legal name, registration number) are printed only when filled in; they and the signatory are reused for the next employee. The reference is `DKS/HR/<year>/<employee code>`, not yet a locked sequence number.

| Works now | Not built yet |
|---|---|
| Readiness checklist | Issuing, reference numbers, history and revisions |
| Salary and letter fields, stored encrypted in `employee_letter_details` | Salary history; `pay_rate` is still unencrypted |
| PDF (dompdf 3.1.6) and Word (written directly, so PHPWord was not needed). GD was not needed | Stored files and signed copies |
| Administrators only; views and downloads audited; rate limited; never cached | A separate HR permission, password re-check, audit viewer |
| Roles and responsibilities listed in both documents; Word files editable | Company settings and template screens |
| Full-time wording only; other employment types are refused | Part-time and fixed-term wording |

- **Switch:** on when `APP_ENV=local`, off elsewhere. `HR_LETTERS_ENABLED` overrides it.
- **Company details:** entered on the Letters tab. Defaults can also be set with `HR_COMPANY_PHONE`, `HR_COMPANY_EMAIL`, `HR_COMPANY_LEGAL_NAME` and `HR_COMPANY_REGISTRATION_NO` in `.env`; the name, address and website are in `backend/config/letters.php`.
- **Database:** needs `php artisan migrate` (one new table). Done on this computer on 28 November.
- **Wording:** the app reads `backend/app/Services/Letters/LetterTemplates.php`. `docs/employee-letters/template/` is only the earlier design prototype; editing it does not change the app.
- **Do not use with real employees** until the legal review and section 3 "Fix these first" are done.

## 1. The templates

| Document | Pages | Sample (fake data) | Template view (field names) |
|---|---|---|---|
| Appointment letter | 2 | [PDF](samples/appointment-letter-SAMPLE.pdf) · [Word](samples/appointment-letter-SAMPLE.docx) | [PDF](fields/appointment-letter-FIELDS.pdf) · [Word](fields/appointment-letter-FIELDS.docx) |
| Employment contract | 4 | [PDF](samples/employment-contract-SAMPLE.pdf) · [Word](samples/employment-contract-SAMPLE.docx) | [PDF](fields/employment-contract-FIELDS.pdf) · [Word](fields/employment-contract-FIELDS.docx) |

### Appointment letter, as PDF

![Appointment letter PDF](previews/appointment-letter-pdf.png)

### Appointment letter, as Word

![Appointment letter in Word](previews/appointment-letter-word.png)

### Employment contract, as PDF

![Employment contract PDF](previews/employment-contract-pdf.png)

### Employment contract, as Word

![Employment contract in Word](previews/employment-contract-word.png)

**Design:** A4, Digikon logo and brand colours (dark `#1D3338`, green `#7DD77F`) on every page, reference number and "page X of Y" in the footer, initials line on each contract page, one monthly salary in figures and words, salary schedule kept on the same page as the signatures. Yellow marks company details nobody has supplied yet. The red line and the SAMPLE watermark exist only in these samples; real drafts would say DRAFT and issued documents would have neither.

**PDF and Word:** both are made from one text source ([template/content.mjs](template/content.mjs)), so the wording always matches. Page breaks can differ slightly (the letter's conditions start on page 1 in Word and page 2 in the PDF).

To rebuild after editing the wording (needs the frontend packages and Microsoft Edge):

```powershell
node docs/employee-letters/template/build.mjs
```

This rebuilds the PDF and Word files, not the preview pictures. The generator is a design prototype, not application code.

### Real details used, and where they came from

| Detail | Value | Source |
|---|---|---|
| Company name | DigiKon Solutions | [digikonsolution.com](https://digikonsolution.com/) |
| Website | digikonsolution.com | Given by you; the site carries the same tagline as the logo |
| Location | Hajipura, Sialkot, Punjab, Pakistan | Given by you. Building and street not yet supplied |
| Governing law and courts | Pakistan law as it applies in Punjab; courts of Sialkot | Drafted from the location; **reviewer to confirm** |
| Phone, HR email, legal name, registration number, signatory | **Still needed** | Not found on the website |

**Your website still shows template placeholders:** the [contact page](https://digikonsolution.com/contact) lists "Suite 502, Orion Tower", "Add your office address" and `hello@example.com`; the privacy policy says its text is sample data; testimonials are placeholders. None of that is used here. Fix it before the website is shared with new joiners.

A different site, `digikonsolutions.pk` (with an "s"), appeared in web search with a Hajipura address, a phone number and an email. It could not be opened, and nothing confirms it is yours, so its contacts are **not** in the templates.

### Employment law figures in the drafts

The [Punjab Labour Code 2026 (Act IX of 2026)](https://clr.org.pk/Labour-Laws/Punjab/Punjab%20Labour%20Code%202026..pdf) was published on 10 February 2026. It starts on a date set by government notification, and **I found no confirmed notification**. Figures below come from search summaries, not from my own reading of the official text.

| Term | In the drafts | What the sources say |
|---|---|---|
| Annual leave | 18 days after 12 months | Code: 18 ([reference copy](https://law.legumlawfirm.co/Punjab-Labour-Code/)). [1969 Ordinance](http://punjablaws.gov.pk/laws/230.html): 14 |
| Casual leave | 10 days | Same under both |
| Sick leave | 8 days | 1969 Ordinance: 8. Code figure from a summary only |
| Probation | 3 months, written decision before it ends | Capped at 3 months. Summaries say a probationer who gets no notice is treated as passed, so the drafts no longer allow extension |
| Notice after confirmation | 30 days | Summaries say 30 days or pay in lieu; 14 for very small workplaces |
| Notice during probation | 7 days | Summaries say the law requires none; 7 days is a contract choice you can change |

Which law applies to your business, and the current position on each figure, is for the reviewer to confirm.

## 2. How it will work

1. **Create the employee** on the dashboard, as today. Only name and email stay required, so saving is never blocked.
2. **Open the new Letters tab** on the employee's profile. For each document it shows a checklist: ready, or exactly which details are missing, each with a link to the field.
3. **Preview.** When everything required is filled in, the admin picks the document, issue date and signatory. The system shows the PDF marked DRAFT. A draft has no reference number and can be repeated freely.
4. **Issue.** The admin confirms. The system assigns the reference number, freezes all the details, creates the PDF and Word files, and records who did it.
5. **View and download** the PDF or Word file from the same tab.
6. **Sign.** Print or send it, collect signatures, upload the signed scan. Status becomes Signed.
7. **Correct a mistake** with a new revision. The old one stays in history, marked Replaced.

```mermaid
stateDiagram-v2
    [*] --> Draft
    Draft --> Issued: issue
    Draft --> Discarded: discard
    Issued --> Sent: mark as sent
    Issued --> Signed: upload signed copy
    Sent --> Signed: upload signed copy
    Sent --> Declined: employee declines
    Issued --> Voided: void with reason
    Sent --> Voided: void with reason
    Issued --> Replaced: new revision issued
    Sent --> Replaced: new revision issued
    Signed --> Replaced: new revision signed
```

A letter whose acceptance date has passed is flagged **Overdue**; nobody's status changes automatically. A signed document is never voided in the system without a written reason and a legal decision behind it.

## 3. What exists today

Based on reading the code on branch `feat/profile-management`.

| Area | Today | Needed |
|---|---|---|
| Create and edit employee | Tabs for account, personal, professional, employment, documents. Only name and email required | Add the missing job and salary fields (section 4) and a Letters tab |
| Completeness score | 18 items including photo, bio, skills and CV; salary is not one of them | A separate readiness check for each document |
| Salary | One number, `pay_rate`, with no currency, period or history; not encrypted | One monthly salary with currency and history, encrypted |
| CNIC and bank account | Encrypted; CNIC reveal is confirmed, rate limited and logged | Reuse the same rules |
| Uploaded HR documents | Private storage, content checks, logged downloads, includes a `contract` type | Reuse for signed scans |
| Audit log | Records actor, action, record and IP; I found no screen that reads it | Letter events, extra detail, a viewer |
| Access | Administrators only for employee data | A specific permission for salary and letters |
| Company legal details | None stored | New settings screen |
| PDF or Word generation | No library installed | Add two libraries (section 6) |

### Fix these first or as part of the build

1. **Deleting an employee erases everything.** `UserAccountService::deleteUser` permanently deletes the account, profile and document files. Issued contracts are legal records: block permanent deletion when one exists and deactivate instead.
2. **The application key may be exposed.** The [attendance plan](../attendance-production-plan.md) records that `client.zip`, whose file list included `backend/.env`, remains in git history (contents not checked). `APP_KEY` protects the CNIC and bank account and would protect salary and letters. Rotating it is not just a settings change: existing values must be re-encrypted, and `cnic_hash` (made with the same key) rebuilt, or duplicate-CNIC checks stop working. Do this before storing anything new.
3. **Salary is stored as readable text** in the database and each edit overwrites the last value.
4. **PHP's GD extension is not enabled** in the command-line PHP on this computer. Image handling in the PDF library is expected to need it. The `intl` extension is also missing.
5. **Every administrator can see every salary**, with a password as the only sign-in factor.

## 4. Required details

L = appointment letter, C = contract. "Required" blocks preview and issue.

### Employee

| Detail | Today | Needed for | Rule |
|---|---|---|---|
| Legal name as on CNIC | `name` (display name, auto-formatted) | L, C | New `legal_name`, defaults to name, admin confirms |
| Father's name | Exists | L, C | Required |
| CNIC | Exists, encrypted | L, C | Required, 13 digits |
| Current address and city | Exist | L, C | Required |
| Salutation (Mr., Ms., none) | Missing | L | Chosen by the admin, never guessed |
| Employee code | Exists, automatic | L, C | Automatic |

### Job

| Detail | Today | Needed for | Rule |
|---|---|---|---|
| Job title (designation) | **Missing** (the headline is public marketing text) | L, C | Required |
| Department | Exists | L, C | Required; names must also be known to the server |
| Employment type | Exists | L, C | Required; decides the wording variant |
| Joining date | Exists | L, C | Required |
| Probation length and end date | End date only | L, C | Months required; end date calculated, editable |
| Contract end date | Exists | C | Required for fixed term |
| Reports to | `team_lead_id` | L, C | Team lead, or a typed name and title |
| Place of work and work mode | **Missing** | L, C | Required |
| Working days and hours | **Missing** (weekly capacity is for planning only) | L, C | Required |
| Notice during and after probation | **Missing** | L, C | Company default, can be changed per person |
| Annual, casual, sick leave days | **Missing** | C | Company default, can be changed per person |
| Non-solicitation period | **Missing** | C | Company default |

### Salary

| Detail | Today | Rule |
|---|---|---|
| Monthly salary | `pay_rate` (period not stated) | One amount, above zero. No allowances or breakdown |
| Currency | **Missing** | Required; PKR by default |
| Amount in words | **Missing** | Generated and tested |
| Effective date | **Missing** | Required; defaults to joining date |
| Payment method | Exists | Required |
| Pay day | **Missing** | Company default |

Existing `pay_rate` values have no stated period or currency, so they must be **checked by a person**, not converted automatically. Bank account numbers are not printed in either document.

### Company and issue

None of these is stored in the application today: registered legal name, trading name, registration and tax numbers, address, phone, HR email, website, governing law and courts, authorised signatories, reference number format, issue date, acceptance deadline.

## 5. Design

### 5.1 New data

| Table | Holds |
|---|---|
| `company_profiles` | Legal details, defaults, logo; each change is a new version |
| `company_signatories` | Name, title, active dates |
| `employee_salaries` | Effective date, currency, encrypted monthly amount, who entered it; rows are added, never edited |
| `letter_templates`, `letter_template_versions` | Type and variant; wording, required fields, status, reviewer, publish date |
| `employee_letters` | Reference number, type, status, template version, encrypted snapshot, file paths and fingerprints, replaces, issue and signature details |
| `letter_events` | Add-only history of each letter |
| `letter_sequences` | Next number per type and year, locked while allocating |

Extend `employee_profiles` with the job fields. Migrations only add; `pay_rate` is removed in a later release after checking.

### 5.2 Templates and versions

- Wording is stored as structured blocks (headings, numbered clauses, tables, signature areas) with named fields such as `{{job.designation}}`, as in the prototype. No free HTML and no uploaded Word templates, so nobody can inject code or macros.
- A version goes **Draft → Approved → Published → Retired**. Approval records the reviewer's name and date.
- A published version can never be edited. A change makes a new version. Old letters keep theirs.
- Publishing fails on an unknown field. Generating fails if any field is empty. No document is ever produced half filled.
- One published version per document type and variant (full time, part time, fixed term). **Only the open-ended full-time wording is drafted so far.**

### 5.3 Snapshot

At issue the system freezes every printed value, the template and company versions, the signatory and the reference number, encrypted, plus a SHA-256 fingerprint of each file. The stored files are the record: viewing or downloading never rebuilds them from current data.

If any detail changed after the preview, issue is refused and the admin previews again. Issue runs once even if the button is pressed twice. If rendering or saving fails, nothing is recorded and partial files are removed. Reference numbers are never reused.

### 5.4 Regeneration and history

- Drafts: regenerate as often as needed; unissued drafts are deleted after 7 days.
- Issued: never changed. "Create revision" copies it, takes current details, and shows what differs before issuing.
- Later changes (raise, promotion, confirmation) are new document types linked to the original, added after version 1.
- The tab lists every letter with status, version, who, when, and downloads.

### 5.5 Signing

| Stage | Method |
|---|---|
| Version 1 | Ink signature, then upload the signed scan; an admin verifies it |
| Version 2 | Employee reads and acknowledges in the app (name, time, IP, file fingerprint). Legal reviewer must confirm what this is worth |
| Later, if needed | E-signature service. Sends salary and identity data to an outside company: needs a separate decision |

Do not place a stored signature picture on documents unless the signatory approves it in writing and only they can trigger it.

### 5.6 Storage

- Private disk only, under `hr-letters/{random id}/`. Not under `employees/{id}/`, because that folder is deleted with the account.
- Files encrypted before saving; random names; no public or permanent links.
- Download goes through the app after a permission check, with "do not cache" headers.
- Back up the database, the files and the key together (key kept separately and securely). Test a restore: losing the key loses the documents.
- Signed and issued documents are kept for the period you decide; no ordinary delete button.

### 5.7 Access

| Person | See salary | Preview and issue | Download | Edit templates |
|---|---|---|---|---|
| Administrator with the new HR permission | Yes | Yes | Yes | Yes |
| Other administrator | No | No | No | No |
| Employee | Own, in own issued documents (version 2) | No | Own issued copies (version 2) | No |
| Team lead, QA | No | No | No | No |
| Agency owner, member, client | **Never** | Never | Never | Never |

Rules are enforced on the server for every request; hiding a button is not protection. A letter id belonging to someone else returns "not found". Ask for the password again before issuing or downloading, add a second sign-in factor for HR administrators, and rate limit preview and download. Existing screens that show salary (`GET /admin/employees/{id}`) must apply the same permission. Granting the permission is itself logged.

### 5.8 Audit

Log: salary viewed and changed, preview, issue, view, PDF download, Word download, marked sent, signed copy uploaded and verified, void, replace, template approved and published, company details changed, permission changed. Store who, what, which record, when and IP. **Never put salary or CNIC values in logs, error reports, web addresses, notifications or email text.**

### 5.9 Safety rules for generation

The PDF engine may not load remote files or run code; allow it to read only its own template assets. Escape every value in both PDF and Word. Limit field lengths. Keep temporary files private and remove them.

### 5.10 Screens and API

- Profile: **Letters** tab (checklist, preview, issue, history, downloads, signed upload); the "Pay rate" box becomes "Monthly salary" with currency and effective date.
- Settings: company details and signatories; templates (view, draft, preview with fake data, approve, publish).

All under `/api/admin`:

| Request | Does |
|---|---|
| `GET /employees/{id}/letters` | History and readiness |
| `POST /employees/{id}/letters/preview` | Draft PDF and a preview token |
| `POST /employees/{id}/letters` | Issue, using the token |
| `GET /letters/{letter}/file/{pdf\|docx}` | View or download |
| `POST /letters/{letter}/status` | Sent, declined, void |
| `POST /letters/{letter}/signed-copy` | Upload signed scan |
| `GET/POST /employees/{id}/salary`, `GET/PATCH /company`, `/letter-templates` | Salary, settings, templates |

The preview is fetched with the signed-in session and shown in the page. Check it works under the current download security headers, which block scripted content.

Generation runs while the admin waits (one short document). Emails, if added, use the existing queue.

## 6. Making the PDF and Word files

| Option | Good | Bad |
|---|---|---|
| **A. One source, written to PDF by dompdf and to Word by PHPWord** | Pure PHP, runs on ordinary hosting, data stays on your server, testable | Limited page styling; two writers to keep in step |
| B. PDF by a headless browser (Browsershot or Gotenberg), Word by PHPWord | Matches these samples most closely | Server also needs a browser, Node or Docker |
| C. Word template, converted to PDF by LibreOffice | PDF follows Word; HR can edit in Word | Needs LibreOffice on the server; uploaded templates are harder to secure |
| D. Created in the admin's browser | Little server work | Result can be altered; no trustworthy record. Rejected |
| E. Online document service | Quick | Sends salary and identity data outside. Rejected |

**Recommendation: A.** First spend a day proving the contract design renders well in dompdf (task EL-004). If it does not, use B for the PDF only; nothing else changes. If you already know the server will run Docker, B is a reasonable first choice.

- The **PDF is the official copy**. The Word file is an editable convenience copy, and issued Word files will say so in the footer. Wording changes for one person should be a clause field in the system, not an edit in Word.
- Libraries to approve before anything is installed: `barryvdh/laravel-dompdf` (brings `dompdf`) and `phpoffice/phpword`. Also enable GD, and add a free font such as Carlito (matches Calibri's spacing) if the server has no Calibri.
- The prototype writes Word files without a library. That is possible in PHP too, with less dependency but more code to maintain.
- Version notes from a web search, **not confirmed on the release pages**: dompdf had several security advisories in July and August 2026 ([example](https://advisories.gitlab.com/composer/dompdf/dompdf/CVE-2026-56722/); sources write the fixed version as 3.1.6 or 3.16). PHPWord fixed a file-reading flaw in 1.4.0 ([advisory](https://cvemon.intruder.io/cves/CVE-2025-48882)) and is [LGPL-3.0](https://packagist.org/packages/phpoffice/phpword). [laravel-dompdf](https://packagist.org/packages/barryvdh/laravel-dompdf) lists Laravel 11. Install the newest patched versions and run `composer audit`.

## 7. Tests

| Level | Must prove |
|---|---|
| Rules | Each missing field blocks issue; date and salary rules; amount in words, including large and decimal values |
| Rendering | PDF and Word contain the same text; no unfilled field; long names, long addresses and special characters (including `<`, `&`) are safe; page count and signature placement hold |
| Records | Issued letters do not change when the profile, template or company changes; stale preview refused; double click and simultaneous issue give one letter and unique numbers; failures leave nothing behind |
| Access | Every role against every new request; one employee cannot reach another's letter; agencies get nothing; salary absent from other responses |
| Audit and storage | Every event logged once; no sensitive values in logs; files encrypted and unreachable by URL; employee with letters cannot be permanently deleted |
| Screens | Checklist, preview, issue, download, signed upload; keyboard and phone width |
| End to end | Create a fictitious employee, issue both documents, download, open in Word and a PDF reader, print on A4 |

The project's test settings use an in-memory database. Keep it that way: never run tests or trials against the local MySQL database, and make sure no cached configuration overrides the test settings.

## 8. Rollout

1. Decisions and legal review start now; development does not wait for the review, but publishing a template does.
2. Build behind an off switch (`HR_LETTERS_ENABLED`).
3. Back up database, files and key; run the additive migrations on a copy first.
4. Release to staging; test with fictitious employees only.
5. Enter company details; check and enter salaries.
6. Publish the reviewed templates; grant the permission to named people.
7. Pilot with one real new joiner, compare every value by hand, then switch on for all.
8. **If something goes wrong:** turn the switch off. Issued files and records stay; do not roll back migrations that hold data. Void a wrong letter and issue a revision.

## 9. Task tracker

Effort is in developer days for one person, tests included; waiting for decisions and legal review is extra.

| Milestone | Developer days |
|---|---|
| M0 Decisions and safety | 2.5-4 |
| M1 Correct data and access | 7-10.5 |
| M2 Templates and generation | 11.5-16.5 |
| M3 Screens | 6.5-9.5 |
| M4 Verify and go live | 4.5-7 |
| **Version 1 total** | **32-47.5 (about 7-10 weeks)** |

Leaving out the template editing screen (EL-305; a developer publishes new wording instead) gives 30-44.5.

| ID | Task | Status | Days | Done when |
|---|---|---|---|---|
| EL-000 | Template design, samples and this plan | Look approved 28 Nov; single salary and real details added | - | Remaining company details filled in |
| **M0** | | | | |
| EL-001 | Answer section 10 | To do | Owner | Each decision recorded here |
| EL-002 | Legal and HR review of wording and variants | To do | External | Reviewer approves a named version in writing |
| EL-003 | Rotate secrets; re-encrypt data and rebuild CNIC hashes | To do | 1-1.5 | Old key unused; CNIC reveal and duplicate check pass |
| EL-004 | Approve libraries, enable GD, prove the PDF design | To do | 1-2 | Both samples match in the chosen engine on the target server type |
| EL-005 | Backups for database, files and key | To do | 0.5 | A restore opens an encrypted file |
| **M1** | | | | |
| EL-101 | Company details and signatories | To do | 1.5-2 | Saved, versioned, logged |
| EL-102 | Job fields and legal name | To do | 1-1.5 | Entered on create and edit, validated |
| EL-103 | Encrypted salary records with history | To do | 2-2.5 | Old pay rates checked by a person; nothing readable in the database |
| EL-104 | Protect records from account deletion | To do | 0.5-1 | Deleting an employee with an issued letter is refused |
| EL-105 | HR permission, password re-check, second factor | To do | 1-2 | Access tests pass for every role |
| EL-106 | Audit detail and viewer | To do | 1-1.5 | Events listed and filterable |
| **M2** | | | | |
| EL-201 | Templates, versions, approval, first versions loaded | To do | 2-2.5 | Published versions cannot be edited |
| EL-202 | Readiness check | To do | 1-1.5 | Same rules on checklist and issue |
| EL-203 | Field values, formatting, amount in words | To do | 1-1.5 | Unit tests pass |
| EL-204 | PDF writer | To do | 2-3 | Approved design reproduced |
| EL-205 | Word writer | To do | 1.5-2.5 | Opens in Word without repair; text matches PDF |
| EL-206 | Preview, issue, snapshot, numbering, encrypted files | To do | 2.5-3.5 | Record tests pass |
| EL-207 | API and permission rules | To do | 1.5-2 | Access tests pass |
| **M3** | | | | |
| EL-301 | Letters tab and checklist | To do | 1.5-2 | Missing items link to their fields |
| EL-302 | Preview and issue screens | To do | 1.5-2 | Draft shown in the app; confirm before issue |
| EL-303 | History, download, void, revision | To do | 1-1.5 | All statuses usable |
| EL-304 | Signed copy upload and verification | To do | 0.5-1 | Status becomes Signed |
| EL-305 | Template screen | To do | 2-3 | Draft, preview, approve and publish work |
| **M4** | | | | |
| EL-401 | Full tests, including end to end | To do | 2-3 | All pass |
| EL-402 | Security review | To do | 1-1.5 | No open serious finding |
| EL-403 | Staging and pilot | To do | 1-1.5 | Pilot signed off |
| EL-404 | Admin guide and switch on | To do | 0.5-1 | Named users can work from the guide |
| **Later** | Employee self-service and acknowledgment; secure delivery; salary revision, confirmation, experience and relieving letters; e-signature; Urdu; bulk generation | Not estimated | | |

## 10. Decisions you need to make

| # | Question | My recommendation |
|---|---|---|
| 1 | Remaining company details: registered legal name, registration and tax numbers, building and street, phone, HR email | Required before any real document |
| 2 | Who signs for the company, and how | Named signatory, ink signature in version 1 |
| 3 | Who reviews the wording | A lawyer familiar with the employment law that applies to you |
| 4 | Policy values: probation, notice, leave days (see section 1 for their basis), hours, pay day, overtime, non-solicitation, governing law and courts. Hours, pay day and non-solicitation are **invented** | You set them; reviewer confirms |
| 5 | Which documents, and when: letter only, contract only, or both; part time, fixed term, intern | Both for full time first |
| 6 | Who may see salary and issue letters; is a second approver needed | Named administrators; one person in version 1 |
| 7 | Salary format | **Decided:** one monthly salary, no breakdown. PKR assumed; reviewer to confirm tax wording |
| 8 | Full or masked CNIC in documents | Full, if the reviewer agrees; access logged |
| 9 | Reference number format | `DKS/HR/2027/0001` for letters, `DKS/EC/2027/0001` for contracts |
| 10 | How the employee receives it; may they download it in the app | Hand over or secure sign-in; no salary documents as email attachments; self-service in version 2 |
| 11 | Word download of issued documents | Allow, marked as editable copy, logged |
| 12 | Where the system will be hosted, and the PDF engine | Decide hosting with the attendance work; option A |
| 13 | How long records are kept | Ask the reviewer and your accountant |
| 14 | Existing employees: create documents for them too | Yes, with the true issue date and a separate effective date; reviewer to confirm wording |
| 15 | Better logo file (SVG or large PNG) | Supply it; the current one is 346 × 96 pixels, about 190 dpi at its printed size, and may look soft on paper |
| 16 | Languages | English only first |

## 11. Not verified

- No lawyer or HR professional has reviewed any wording. I make no claim that it meets any law.
- Whether the Punjab Labour Code 2026 is in force, and most of the figures taken from it.
- Whether the Code requires further terms in an employment contract, such as end-of-service benefits. The drafts were not checked against the whole Code.
- Word files were opened and page-checked in Microsoft Word on this computer only; not in LibreOffice, Google Docs or on phones.
- The sample PDFs were printed by Microsoft Edge, not the proposed server engine. Nothing was printed on paper.
- Library versions and licences were not confirmed on their release pages.
- The server environment is unknown; the web server's PHP extensions were not checked.
- The contents of the file with possibly exposed secrets were not checked.
- Findings come from reading code; the application and its tests were not run.
- Effort figures are estimates.
