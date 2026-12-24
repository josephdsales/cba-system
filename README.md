# Computer-Based Assessment (CBA) System

Mobile-friendly online exam system: **PHP + MySQL**. Upload to any web host, open on computer or mobile phone browser. Data lives in **MySQL**, so redeploying/uploading new PHP files **never deletes data**.

## Features (as requested)

- **1 Admin account**: add / edit / delete teacher accounts; manage sections & students; **reset any user password**; view reports.
- **Student self-registration**: asks for **Fullname, Gender, Section, Username, Password**.
- **Teacher**:
  - Create exams (title, section, time limit, passing %, draft/published/closed)
  - **Import exam from Word (.docx)** — see format below
  - **Add / edit / delete own sections** (teacher-created sections are visible only to that teacher)
  - **Images in questions & choices** — attach a picture to the question stem **and/or to each A–D option** (diagrams, charts, photos, screenshots). JPEG / PNG / GIF / WebP up to 8 MB each, automatically compressed to fit 2 MB. Students see them while taking the exam, in their review, and in the PDF downloads.
  - **Backup & restore** — download all of your exams (questions, answer keys, points, images **and that exam's results**: who was assigned, every attempt and every answer) as one `.json` file, or a single exam, and import it back later. Importing always adds **new draft copies**; nothing existing is ever changed. Admins can do the same for any one teacher — or for **every teacher at once** — from the Teachers page. See below.
- **Admin & sections**: admin sees all sections and can **assign a section to a specific teacher** (or leave it shared). Assigned sections are read-only for the teacher.
  - Add / edit / delete questions (MCQ, True/False, Identification, **Essay**)
  - View results per exam + question analysis + **grade essays** (pending list with counts)
- **Reports**: per-exam **scores of students + summary (takers, average, highest 🏆 with name, lowest with name)**; printable.
- **Mobile responsive**: works on phones, tablets, desktops.
- **Timer + auto-submit**, one submission per student, anti-retake.
- **Anti-cheat (optional, off by default)**: when enabled in Admin → Settings, switching tabs/apps or minimizing gives the student 3 warnings; the exam auto-submits on the next switch. Teachers see an `AUTO-SUBMITTED (n tab switches)` badge on the review page.

## Project location

`C:\Users\Admin\Documents\Projects\cba-system`

## Run locally (optional, needs PHP + MySQL)

1. Create DB and import `database/schema.sql` (via phpMyAdmin or MySQL Workbench).
2. Edit `includes/config.php` (DB_HOST / DB_NAME / DB_USER / DB_PASS).
3. Serve: `php -S localhost:8000` from this folder, open `http://localhost:8000/install.php`.
4. Create admin account → **delete `install.php`** → login.

## Deploy to Render (free, mobile-accessible URL)

The app runs on Render's **free web service**; the database is **Neon free Postgres** (1 GB, no credit card, **never expires** — unlike Render's free Postgres, which self-deletes 30 days after creation). The app auto-detects `DATABASE_URL` and uses Postgres. No code changes needed.

### Fresh setup

1. Put this folder on GitHub: github.com → New repository → **Add file → Upload files** → drag in all files from `cba-system` (no git CLI needed).
2. Neon.com → sign up (free) → create a project → **Connect → Direct** → copy the connection string (do **not** use the `-pooler` one).
3. Render.com → **New → Blueprint** → connect that repo → creates `cba-system` (Docker web service, free).
4. Render dashboard → `cba-system` → **Environment** → add `DATABASE_URL` = the Neon connection string.
5. Open `https://cba-system.onrender.com/install.php` → create the **admin account** → **delete `install.php`** → login.
6. Share the URL — works on phones and computers.

### Migrate an existing Render Postgres database (do this before it expires!)

1. Render dashboard → `cba-system` → **Environment** → add three env vars (keep the existing `DATABASE_URL` untouched for now):
   - `OLD_DATABASE_URL` = the **current** `DATABASE_URL` value (copy it first)
   - `NEW_DATABASE_URL` = the Neon connection string
   - `MIGRATE_KEY` = any secret text you make up
2. Open `https://cba-system.onrender.com/db_migrate.php?key=YOUR_MIGRATE_KEY` → click **Copy data now** → every table must show ✔ (counts match).
3. On the same Environment page, change `DATABASE_URL` to the **Neon** string → Render redeploys → log in and verify all data.
4. Clean up: delete `db_migrate.php` from the GitHub repo, remove the three temp env vars, and delete the old `cba-db` database in Render (Dashboard → Databases → Delete).

> ⚠️ Deleting `install.php` on Render: after setup, remove the file from your GitHub repo (open file → ⋯ → Delete) — Render auto-redeploys without it. Or leave it; it only recreates tables (IF NOT EXISTS) and upserts admin, never wipes data.
>
> ⏳ Free-plan note: the Render service sleeps after inactivity — first load takes ~30–60s to wake up. Neon's database also pauses when idle (~1–3s to wake), which is hidden behind Render's own wake-up. Normal on free tiers.

## Deploy to web hosting (cPanel / any PHP + MySQL host)

1. **Create MySQL database** in hosting panel (e.g. `school_cba`), plus a MySQL user; note host/user/pass/db.
2. In **phpMyAdmin → Import** `database/schema.sql` (one time only).
3. Upload **all files** in this folder to `public_html/` (or `public_html/cba/`) via File Manager / FTP.
4. Edit `includes/config.php` with your hosting DB credentials — or set env vars `DB_HOST/DB_NAME/DB_USER/DB_PASS`.
5. Visit `https://yourdomain.com/install.php` → create the **single admin account** → **delete `install.php`**.
6. Share the URL — students/teachers open it on **mobile or computer**, register / login, done.
7. **Future updates**: just re-upload PHP files. **Never re-import schema.sql** (that would wipe data). The SQL database is separate from the files, so data persists across deploys.

## Accounts & flow

- `install.php` creates the admin (1 account).
- Admin → Teachers → add teacher accounts.
- Teacher → Sections → add sections (e.g. BSIT-1A).
- Student → Register → pick section → Login → Available Exams → Take → My Scores.
- Student / Teacher → Password (top menu) → change own password (current password required; admin can still reset any password).
- Admin → Students → reset any password. Admin → Reports → scores/summary/highest/lowest.
- Admin → Settings → turn student self-registration on/off (off hides the Register links and blocks `register.php` submissions).
- Names are stored UPPERCASE (students + teachers). Existing rows: **Admin → Settings → Convert existing names to UPPERCASE**.
- Teacher → Student Results → search by last/first name → view all that student's attempts across your exams, with per-item review and PDF download.

## Images in questions & choices

Teacher → Exams → Questions: under **Question image** and under each **Option A–D** use *Choose file* to attach a picture. Existing pictures show as a thumbnail with a **Remove image** checkbox. Everything else (text, points, correct answer) is unchanged, and a question without images behaves exactly as before.

- **Where they are stored: inside the database** (base64, columns `question_image` / `option_a_image` … `option_d_image` on `questions`). Files on disk were deliberately avoided — Render's free plan wipes the filesystem on every redeploy, while the database survives. The columns are added automatically by `ensure_question_images()` the first time any question page loads; no manual migration is needed.
- **Limits**: JPEG/PNG/GIF/WebP only (checked by real content, not by file name). Uploads up to 8 MB are accepted and **automatically compressed to fit 2 MB** before storing (downscaled to 1600 px on the longest side, then a quality ladder is applied — a PNG/GIF/WebP that still won't fit is re-encoded as JPEG). Only a file that cannot be squeezed under 2 MB is rejected. The server's PHP `upload_max_filesize` is raised to 8 MB in the Docker image so big photos reach the app in the first place.
- **PDF downloads** embed the images too (the `MiniPDF` writer in `includes/pdf.php` gained an `addImage()` / DCTDecode path). The Docker image now installs **GD**, which is used for downscaling/compressing on upload and for re-encoding PNG/WebP for the PDF; without GD the site still works and simply skips those conversions (oversized uploads then can't be compressed and are reported).
- **Word (.docx) import brings pictures across** — every image found in the document is attached to the question stem (or to the `A.`–`D.` choice) it sits next to, compressed with the same 2 MB ladder as manual uploads, and stored in the database the same way. One file may carry **at most 30 pictures**; anything beyond that — or a picture that cannot be read — is left out and the preview states exactly how many were skipped before you confirm the import.
- If you attach several large images in one save, the combined upload must stay under PHP's `post_max_size` (48 MB); the page reports this clearly instead of failing silently.

## Word import format (.docx)

In Word, type questions like this (blank line between questions), save as `.docx`, upload via Teacher → Exams → Import Word:

```
Q1. What is the capital of the Philippines?
A. Cebu
B. Manila
C. Davao
D. Baguio
Answer: B
Points: 1

Q2. The Earth is flat.
Answer: False
Points: 1

Q3. Who is the national hero of the Philippines?
Answer: Jose Rizal
Points: 2

Q4. Arrange the following steps in the correct order.
Type: Arranging Steps
Step 1. Open the box
Step 2. Remove the manual
Step 3. Plug in the power cord
```

All four question types are supported: **Multiple Choice** (options `A.`–`D.` + `Answer: B`), **True/False** (`Answer: True`/`False`), **Identification** (`Answer:` + exact text), and **Arranging Steps** (`Type: Arranging Steps` + `Step N. ...` lines listed **in the correct order**; plain numbered lines like `1. ...` also work). The system shuffles the steps for students. A ready example is in `sample_exam.txt` (copy into Word and save as .docx to test).

**Pictures inside the .docx are imported too** (up to 30 per file): an image placed under the question stem becomes the question's image, and an image on an option's line becomes that option's image. The preview shows every picture exactly as students will see it, so you can check the pairing before anything is saved.

## Backup & restore (per teacher)

Teacher → Exams has three backup controls in the toolbar, plus a **Backup** link on every exam row:

- **⬇ Backup all** — one `.json` file with every exam that teacher owns and **every question in it**: text, A–D choices, answer key, points, order, arranging-steps data **and all images** (carried as base64, so the file is fully self-contained). Each exam also carries its **results**: who was assigned, every attempt (score, total, %, times, tab-violation/remedial flags, shuffle seed) and every per-question answer.
- **Backup** (exam row) — the same, for just that one exam.
- **Import backup** — upload a `.json` file made by either button.

**Admins get the same controls on the Teachers page:** every teacher row has its own **Backup** link (that teacher's exams only), the toolbar has **⬇ Backup all teachers** (one `.json` with every teacher's exams, each recording its owner as `teacher_username`) and **Import backup**. An admin restore matches sections against the **full** section list and puts each exam back under the teacher named in the file — an exam whose teacher is unknown here lands under the importing admin's account, and the confirmation says how many. `teacher_username` is an additive key: files from before it existed import fine (they restore under the importing account), and a *teacher* importing a file always owns what it imports, so no one can plant exams in another teacher's list.

How it behaves:

- **Results travel with the file, always.** Each attempt carries the student's **username** and each answer points at a question by its **position** in the exam — never by a database id — so a file can be restored on another server or another account. On import, a result or assignment whose student does not exist on this server is **skipped and counted**; accounts are never invented. Create the student first, then re-import, to attach those results.
- **The file contains student grades.** Once results are included it is a class record, not just teaching material — store it accordingly.
- **Importing always creates new copies.** Every exam in the file becomes a brand-new **Draft** exam under the account doing the import; nothing that already exists is ever updated or deleted. Importing the same file twice simply makes two copies — each with its own copy of the results — so it is always safe to re-import. Publish an imported exam when you want students to see it.
- **Sections are matched by name.** If the file names a section that does not exist on this server, the exam is imported open to all sections — the confirmation message says how many.
- **Subjects are matched by name too.** A subject the file names that this server does not have is **added to the admin's subject list** during the import, so a restored exam keeps its subject instead of coming back as *Unspecified*. Nothing that already exists is touched.
- **No database ids travel in the file**, so a backup can move between servers or between teacher accounts. Any unreadable image is skipped and counted in the confirmation instead of failing the whole import.
- Imports run inside a transaction: if anything fails halfway, **nothing** is saved.
- Limits: 40 MB per file, 500 exams and 10 000 questions per import. A large semester with many image-heavy exams can reach that — use the per-exam **Backup** link when it does. The server's PHP `upload_max_filesize` must allow at least 40 MB for the upload to reach the app (the Docker image sets it to 48 M); if it is lower, PHP rejects the file before the system can see it.

A backup covers the exams of one teacher — or, from the Teachers page, of every teacher — and their results; student accounts, sections and global settings live in the database and are covered by the usual database backup, not by this file.

## Word download (.docx) for results

Every result review now offers **two** downloads instead of one:

- **⬇ Download as PDF** — the fixed-layout record, as before.
- **⬇ Download as Word** — a `.docx` with the *same* content, on the student's own result page (`student_review.php`) and on the teacher's per-student review (`teacher_review.php`).

Why it exists: `includes/pdf.php` writes text with a Helvetica font encoded as WINDOWS-1252, so symbols with no Latin-1 equivalent are **dropped** (`π √ ∑ α θ ∞ ≈`) or approximated (`≤` becomes `<=`). For a mathematics paper that is a real loss. A `.docx` is UTF-8 XML inside a ZIP — Word lays it out with the reader's own fonts, so **every symbol survives** and nothing has to be subset.

How it is built:

- `includes/review_export.php` is the single source of truth for what a result contains: `review_load()` fetches the attempt (role-scoped) and `review_blocks()` turns it into a list of text/image blocks. Both the PDF and the Word exporters walk that same list, so the two formats cannot drift apart.
- The **student** version never queries `correct_answer` or `steps_data` — the answer key is not in the document, only a `Correct`/`Wrong` marker and the student's own answers. The teacher version includes the key.
- `includes/docx.php` is a small OOXML writer (no libraries beyond PHP's `zip` extension, already installed in the Dockerfile). Question and choice pictures are embedded as real Word images, scaled to fit the page. The **footer matches the PDF** — same school line at the bottom of every page, with live `PAGE`/`NUMPAGES` fields for "Page X of Y".
- Both formats shuffle questions with the attempt's `shuffle_seed`, so the order matches what the student actually answered.

Other exports (summary, class record, all-exams) are still PDF-only.

### PDF accent fix (every PDF the system produces)

`includes/pdf.php` writes text as WINDOWS-1252 bytes (`esc()`) but never told the font which code table that was, so **each viewer guessed** — in Chrome's PDF viewer `DOÑA é ñ` came out as `DOÑA Ø æ` (tilde over the wrong letter, `é` as `Ø`, `ñ` as `æ`). This is what made the **Download All Results** footer look misspelled.

Both base-14 fonts now declare `/Encoding /WinAnsiEncoding`, which is exactly the table `esc()` targets. ASCII is identical in both tables, so characters that already worked cannot change — this can only fix them. Verified side by side in Chrome with byte-identical PDFs differing only in that entry. The school name is also now spelled `DOÑA` (with the tilde) in every PDF footer, matching `includes/footer.php`.

## Import students (CSV)

**Admin → Students → 📥 Import students (CSV)** enrolls a whole class in one go.

- **Same format as the export.** Columns are `Fullname,Gender,Section,Username`, and Fullname is `LAST, FIRST [M.]` — exactly what `admin_students.php` exports, so the workflow is *⬇ Download (Excel) → fix it in Excel → import it back*. A headers-only template is one click away (`admin_students.php?import=template`). Comma, semicolon and tab separators all work, a UTF-8 BOM and CRLF line endings are handled, and `M`/`F` count as `Male`/`Female`.
- **One password for everyone.** You type a single default password in the form (min 6 characters) and every student in the file gets it — hand it out to the class once. Per-student **Reset PW** still works afterwards.
- **Preview, then confirm.** Nothing is written when you upload: the file is parsed and each row is shown with its status (bad gender, missing field, unknown section, duplicate username — in the file *or* already in the system). Only **Create N student(s)** inserts the clean rows, inside one transaction that re-checks usernames as it goes. **Cancel** discards the preview; rows with problems are skipped and counted in the result message.
- **Limits:** 1000 rows and 2 MB per file, and a preview expires after 30 minutes.
- Names go through the same `to_upper_name()` normalisation as the Add form, so an imported student is indistinguishable from a typed one.

The parsing and validation live in `includes/student_import.php` with no database and no HTML, so they can be tested on their own; the rest of the flow (upload, session preview, transaction, flash messages) is exercised against the real page over HTTP.

## Subjects

**Admin → Subjects** manages the list of subjects (Mathematics, Filipino, …). A subject belongs to the **exam**, not to the teacher — a teacher who handles two subjects in one section simply tags each exam accordingly, so no teacher profile or section-teacher redesign is involved.

- **Tagging.** The exam create/edit form has a **Subject** dropdown next to Section. Exams that predate the feature show **Unspecified** and can be retagged at any time by editing them.
- **Filtering.** The teacher's exam list, the student's exam list and **My Scores** all have a subject filter (All subjects / Unspecified / one subject), each with a Subject column beside the title.
- **Downloads follow the filter.** *⬇ Download All Results (PDF)* carries the selected subject (`student_scores_download.php?subject_id=N`), so the PDF holds exactly the rows on screen, with a **SUBJECT** column. The single-result download (`student_download.php`, PDF or Word) prints `Subject: …` under the title whenever the exam has one — the browser-print slip on the review page shows the same line.
- **Deleting is guarded.** A subject still used by exams cannot be deleted (the message says how many), so no exam silently loses its tag; retag those exams first.
- **No manual migration.** The `subjects` table and `exams.subject_id` are created idempotently by `ensure_subjects()` in `includes/schema.php` on first use, and by the schema files on a fresh install.
- **Backup:** the subject travels **by name** in a backup file; if this server does not have it, the import adds it to the admin's subject list so the restored exam keeps its tag instead of coming back as *Unspecified* (see *Backup & restore* above).

## Files

| File | Purpose |
|---|---|
| `index.php` / `register.php` / `dashboard.php` / `logout.php` | Auth + routing |
| `install.php` | One-time setup (delete after use) |
| `uppercase_names.php` | Legacy redirect → Admin → Settings (safe to delete) |
| `admin_teachers.php` / `admin_students.php` / `admin_sections.php` / `admin_subjects.php` / `admin_reports.php` / `admin_settings.php` | Admin panel |
| `teacher_exams.php` / `teacher_questions.php` / `teacher_import.php` / `teacher_results.php` / `teacher_student_results.php` / `teacher_sections.php` / `teacher_password.php` | Teacher panel |
| `student_exams.php` / `student_take.php` / `student_scores.php` / `student_password.php` | Student panel |
| `sections_manage.php` | Shared sections logic (admin + teacher) |
| `includes/` | config, auth, header/footer, `schema.php` (migrations), `qimages.php` (question images), `backup.php` (per-teacher backup), `student_import.php` (CSV student import), `pdf.php` (PDF writer), `docx.php` (Word writer), `review_export.php` (shared result content for PDF + Word) |
| `student_download.php` / `teacher_download.php` | Result downloads — PDF or Word (`?format=docx`) |
| `assets/` | responsive CSS + exam timer JS |
| `database/schema.sql` | MySQL schema (import once) |
