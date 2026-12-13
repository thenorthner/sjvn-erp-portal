# Bringing existing documents into the DMS

For the first load of documents from shared drives or an old system, about 1 TB across all projects and departments.

## 1. Create the projects and departments

Make a CSV file (UTF-8) with one row per department:

```csv
project_code,project_name,project_quota_gb,department,department_quota_gb,project_kind
NJHPS,Nathpa Jhakri Hydro Power Station,200,Finance,20,hydro
NJHPS,Nathpa Jhakri Hydro Power Station,200,HR,10,hydro
RHPS,Rampur Hydro Power Station,150,Finance,15,hydro
```

`project_kind` is optional: `standard`, `hydro`, `solar`, `wind` or `transmission` (empty means standard). A new
project's departments start with that kind of plant's folders (for hydro: Contracts and LoAs, MDCC, Acceptance
letters, Drawings, Bank guarantees, …), each with its missing-document checklist.

```bash
php dms/cli/workspaces.php --csv=workspaces.csv --as=it.admin@sjvn.nic.in --dry-run
php dms/cli/workspaces.php --csv=workspaces.csv --as=it.admin@sjvn.nic.in
```

Then give every department its Dept Admin in Document administration → Roles and people.

## 2. Import each department's folder

Copy (or mount read-only) the department's old folder on the server, then:

```bash
php dms/cli/import.php --source=/mnt/old/NJHPS/Finance --project=NJHPS --department=Finance \
    --owner=dept.admin@sjvn.nic.in --into="Legacy" --dry-run
php dms/cli/import.php --source=/mnt/old/NJHPS/Finance --project=NJHPS --department=Finance \
    --owner=dept.admin@sjvn.nic.in --into="Legacy"
```

- The dry run checks every file (type, content, size, name, folder depth) and says whether the department's quota is enough. Raise the quota first if it is not.
- Every file goes through the same checks as a browser upload: allowed types only, content must match the extension, Office macros and remote links refused, antivirus, encryption, audit row.
- The folder structure is kept under `--into`. Names with `/ \ : * ? " < > |` are cleaned to `_`. Folders deeper than 8 levels, symbolic links, empty files and hidden or temporary files are skipped.
- The report (CSV, printed at the end) lists every file with its result and reason. Hand the skipped list to the department.
- If a run stops (quota full, power cut, Ctrl-C), run the same command again: files already stored with the same content are recognised and skipped.
- A file whose name already exists with different content is skipped. `--on-conflict=version` stores it as a new version instead.
- `--classification=confidential` (or another level) sets the classification for everything in that run; the default is Internal.

## 3. Large files from the browser

Files larger than one chunk (up to 4 MB, depending on the PHP limits) are sent in chunks. A dropped connection is retried automatically; if it stays down, pressing Upload again carries on from where it stopped. The limit per file is 500 MB (`DMS_MAX_UPLOAD_MB`).
