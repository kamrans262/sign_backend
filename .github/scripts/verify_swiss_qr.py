"""Decode the actual rendered PDF, not the input QR string or raw matrix."""
import sys
from pathlib import Path
from PIL import Image
import zxingcpp

root, kind = Path(sys.argv[1]), sys.argv[2]
expected = (root / f"{kind}-qr.txt").read_bytes()
pages = sorted(root.glob("page-*.png"))
assert pages, "No rendered PDF pages"
found = []
for page in pages:
    with Image.open(page) as source:
        im = source.convert("L")
        # A4: expected symbol at x=67 mm, y=209 mm, 46 mm square.
        # Include the mandatory quiet zone in the crop.
        crop = im.crop(tuple(round(v) for v in (
            62/210*im.width, 204/297*im.height,
            118/210*im.width, 260/297*im.height)))
        crop.save(root / f"crop-{page.stem}.png")
        for name, img in [("page", im), ("payment-part", crop)]:
            results = zxingcpp.read_barcodes(img, formats=zxingcpp.BarcodeFormat.QRCode)
            print(page.name, name, "decoded symbols:", len(results))
            for result in results:
                found.append(bytes(result.bytes))
                print("decoded bytes:", len(result.bytes), "expected bytes:", len(expected))
assert expected in found, f"No exact match in {len(found)} independently decoded symbols"
assert all(x == expected for x in found), "Unexpected additional QR content in PDF"
print("Rendered QR verified byte-for-byte")
