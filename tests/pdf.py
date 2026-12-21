"""Render with the packaged code and fonts, independently of the source tree."""
import json
from pathlib import Path
import re
import subprocess
from tempfile import TemporaryDirectory
import unicodedata
from zipfile import ZipFile


def inspect(*args):
    return subprocess.check_output(args, text=True)


def normalized(text):
    text = unicodedata.normalize("NFKC", text)
    return re.sub(r"[\s\u202a-\u202e]", "", text)


with TemporaryDirectory() as work:
    root = Path(work)
    with ZipFile("dist/cloudprint-opencart3.ocmod.zip") as archive:
        archive.extractall(root)
    subprocess.run(["php", str(Path("tests/pdf.php").resolve())], cwd=root, check=True)

    for catalog in (root / "upload/system/library/cloudprint/languages").glob("*.json"):
        pdf = root / (catalog.stem + ".pdf")
        label = json.loads(catalog.read_text())["testPage"]
        raw = inspect("pdftotext", pdf, "-")
        text = normalized(raw)
        # Poppler extracts the Latin and Arabic runs in visual order.
        if catalog.stem == "ar":
            if "CloudPrint" not in re.sub(r"[\u202a-\u202e]", "", raw).split():
                raise SystemExit("Missing space between RTL and Latin text")
            label = label.replace("CloudPrint", "")
        if normalized(label) not in text or "CloudPrint" not in text or "(A4)" not in inspect("pdfinfo", pdf):
            raise SystemExit(f"Incorrect test page for {catalog.stem}: {text}")
    order = root / "order.pdf"
    text = normalized(inspect("pdftotext", order, "-"))
    for value in ["SKU-2401", "Київ", "Łódź", "التوصيل", "رقم الطلب", "12345"]:
        if normalized(value) not in text:
            raise SystemExit(f"Missing order text {value}: {text}")
    images = inspect("pdfimages", "-list", order).splitlines()[2:]
    if "hidden-" in text or sorted(int(line.split()[3]) for line in images) != [11, 12]:
        raise SystemExit("Unexpected template content in PDF")
    print("Verified packaged A4 samples, multilingual order details and catalog image isolation")
