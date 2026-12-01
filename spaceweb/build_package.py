"""Build a deployment ZIP without credentials, tests or generated user content."""
from pathlib import Path
from zipfile import ZipFile, ZIP_DEFLATED
import sys
root = Path(__file__).resolve().parent
students_update = sys.argv[1:2] == ['--students-update']
paths = sys.argv[2:] if students_update else sys.argv[1:]
out = Path(paths[0]) if paths else Path('/tmp/students-update.zip' if students_update else '/tmp/bridge-spaceweb.zip')
if students_update:
 files = [root/'UPDATE-STUDENTS.md']
 files += [root/'bridge-app'/n for n in ['auth.php','students.php','rewards.php']]
 files += [root/'public_html'/n for n in ['api.php','app.js','management.js','index.html']]
else:
 files = [root/'INSTALL.md']
 files += [root/'bridge-app'/n for n in ['bootstrap.php','auth.php','students.php','schema.sql','notify.php','config.example.php','recover-admin.php','attendance.php','rewards.php','rewards-schema.sql','feedback.php','telegram.php']]
 files += [root/'public_html'/n for n in ['index.html','style.css','app.js','management.js','inbox.js','api.php','install.php','.htaccess']]
 files += sorted((root/'public_html/assets').glob('*.webp'))
 files += [root/'public_html/uploads/.htaccess']
assert all(p.is_file() for p in files)
with ZipFile(out,'w',ZIP_DEFLATED) as z:
 for p in files: z.write(p,p.relative_to(root))
with ZipFile(out) as z:
 assert z.testzip() is None
 assert not any(n.endswith('/bridge-config.php') or '/storage/' in n for n in z.namelist())
print(f'{out}: {len(files)} files, {out.stat().st_size} bytes')
