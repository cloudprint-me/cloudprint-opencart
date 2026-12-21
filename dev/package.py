"""Build and verify the OpenCart 3 installer from production dependencies."""
import argparse
import hashlib
import json
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo

ROOT = Path(__file__).resolve().parents[1]
PACKAGE = ROOT / "dist/cloudprint-opencart3.ocmod.zip"
LIBRARY = ROOT / "upload/system/library/cloudprint"
VENDOR = LIBRARY / "vendor"
MODULE = [
    "admin/controller/extension/module/cloudprint.php",
    "admin/language/*/extension/module/cloudprint.php",
    "admin/view/javascript/cloudprint/admin.css",
    "admin/view/javascript/cloudprint/Onest-Cyrillic.woff2",
    "admin/view/javascript/cloudprint/Onest-Latin.woff2",
    "admin/view/javascript/cloudprint/Onest-OFL.txt",
    "admin/view/javascript/cloudprint/connection-printer.svg",
    "admin/view/javascript/cloudprint/logo.svg",
    "admin/view/javascript/cloudprint/opencart.svg",
    "admin/view/template/extension/module/cloudprint.twig",
    "admin/view/template/extension/module/cloudprint_button.twig",
    "catalog/controller/extension/module/cloudprint.php",
    "system/library/cloudprint/LICENSE",
    "system/library/cloudprint/THIRD_PARTY_NOTICES.txt",
    "system/library/cloudprint/fonts/DejaVu-LICENSE.txt",
    "system/library/cloudprint/fonts/DroidSansFallback.ttf",
    "system/library/cloudprint/fonts/DroidSansFallback.ufm",
    "system/library/cloudprint/fonts/DroidSansFallback-NOTICE.txt",
    "system/library/cloudprint/fonts/NanumGothic-Regular.ttf",
    "system/library/cloudprint/fonts/NanumGothic-Regular.ufm",
    "system/library/cloudprint/fonts/NanumGothic-OFL.txt",
    "system/library/cloudprint/fonts/installed-fonts.json",
    "system/library/cloudprint/*.php",
    "system/library/cloudprint/languages/??.json",
]
REQUIRED = [
    "autoload.php", "composer/autoload_real.php",
    "dompdf/dompdf/src/Dompdf.php",
    "dompdf/dompdf/lib/fonts/DejaVuSans.ttf",
    "dompdf/dompdf/lib/fonts/mustRead.html",
    "dompdf/dompdf/lib/res/sRGB2014.icc.LICENSE",
    "dompdf/dompdf/VERSION",
    "khaled.alshamaa/ar-php/src/Arabic.php",
    "khaled.alshamaa/ar-php/src/data/ar_glyphs.json",
]


def files():
    lock = json.loads((LIBRARY / "composer.lock").read_text())
    installed = json.loads((VENDOR / "composer/installed.json").read_text())
    expected = {p["name"]: p["version"] for p in lock["packages"]}
    if expected != {p["name"]: p["version"] for p in installed["packages"]}:
        raise SystemExit("Install production dependencies from composer.lock first")
    paths = {VENDOR / item for item in REQUIRED}
    for pattern in MODULE:
        matches = list((ROOT / "upload").glob(pattern))
        if not matches:
            raise SystemExit(f"Missing module files: {pattern}")
        paths.update(matches)
    paths.update((VENDOR / "composer").glob("*.php"))
    paths.update([VENDOR / "composer/LICENSE", VENDOR / "composer/installed.json"])
    for package in expected:
        directory = VENDOR / package
        licenses = list(directory.glob("LICENSE*"))
        if not licenses:
            raise SystemExit(f"Missing dependency license: {package}")
        paths.update(licenses)
        paths.update(directory.glob("CREDITS*"))
        paths.update(directory.glob("AUTHORS*"))
        if package == "khaled.alshamaa/ar-php":
            # Only the glyph shaper and its mapping table are required.
            continue
        for subdir in ["src", "lib", "maps"]:
            paths.update(p for p in (directory / subdir).rglob("*") if p.is_file())
    result = {}
    for path in sorted(paths):
        name = path.relative_to(ROOT)
        if any(part.startswith(".") for part in name.parts):
            continue
        if not path.is_file() or path.resolve() != path or path.suffix in {".pem", ".key", ".log", ".zip"}:
            raise SystemExit(f"Invalid installer file: {name}")
        result[name.as_posix()] = path
    return result


def build(sources):
    PACKAGE.parent.mkdir(exist_ok=True)
    with ZipFile(PACKAGE, "w") as archive:
        for name, path in sources.items():
            entry = ZipInfo(name)
            entry.external_attr = 0o100644 << 16
            archive.writestr(entry, path.read_bytes(), compress_type=ZIP_DEFLATED)


def verify(sources):
    with ZipFile(PACKAGE) as archive:
        if archive.namelist() != list(sources):
            raise SystemExit("Unexpected or missing installer files")
        for name, path in sources.items():
            if archive.read(name) != path.read_bytes():
                raise SystemExit(f"Stale installer file: {name}")
    print(f"{len(sources)} files verified in {PACKAGE.name}")
    checksum = f"{hashlib.sha256(PACKAGE.read_bytes()).hexdigest()}  {PACKAGE.relative_to(ROOT)}"
    print(checksum)
    return checksum


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--verify", action="store_true", help="Check an existing package")
    args = parser.parse_args()
    sources = files()
    if not args.verify:
        build(sources)
    checksum = verify(sources)
    if not args.verify:
        (ROOT / "SHA256SUMS").write_text(checksum + "\n")
