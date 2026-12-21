"""Non-distribution files beside production assets must never enter the ZIP."""
import sys
from pathlib import Path
from tempfile import NamedTemporaryFile

sys.path.insert(0, str(Path("dev").resolve()))
import package

assets = package.ROOT / "upload/admin/view/javascript/cloudprint"
with NamedTemporaryFile(dir=assets, suffix=".bak") as backup:
    if Path(backup.name) in package.files().values():
        raise SystemExit("Local asset backup included in installer")
