#!/usr/bin/env python3
"""Build the Class 9 Quadrilaterals MMWP figure zip: cases.json + case1.png …"""
from __future__ import annotations

import json
import zipfile
from pathlib import Path

from PIL import Image, ImageDraw, ImageFont

ROOT = Path(__file__).resolve().parents[1]
OUT_DIR = ROOT / "samples" / "class9-p2-ch4-quadrilaterals-mmwp"
ZIP_PATH = ROOT / "samples" / "class9-p2-ch4-quadrilaterals-mmwp.zip"
JSON_PATH = OUT_DIR / "cases.json"


def font(size: int) -> ImageFont.FreeTypeFont | ImageFont.ImageFont:
    for path in (
        Path(r"C:\Windows\Fonts\arial.ttf"),
        Path("/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf"),
    ):
        if path.is_file():
            return ImageFont.truetype(str(path), size)
    return ImageFont.load_default()


def new_canvas() -> tuple[Image.Image, ImageDraw.ImageDraw]:
    image = Image.new("RGB", (760, 500), "white")
    return image, ImageDraw.Draw(image)


def label(draw: ImageDraw.ImageDraw, xy: tuple[int, int], text: str, size: int = 22) -> None:
    draw.text(xy, text, fill="#0f172a", font=font(size))


def polygon(draw: ImageDraw.ImageDraw, points: list[tuple[int, int]], fill: str = "#ecfeff") -> None:
    draw.polygon(points, fill=fill, outline="#0f766e")
    draw.line(points + [points[0]], fill="#0f766e", width=4)


def case1() -> None:
    image, draw = new_canvas()
    a, b, c, d = (150, 360), (520, 360), (620, 150), (250, 150)
    polygon(draw, [a, b, c, d])
    label(draw, (a[0] - 28, a[1] + 8), "A")
    label(draw, (b[0] + 8, b[1] + 8), "B")
    label(draw, (c[0] + 8, c[1] - 28), "C")
    label(draw, (d[0] - 28, d[1] - 28), "D")
    label(draw, (310, 372), "18 m")
    label(draw, (155, 240), "11 m")
    label(draw, (175, 318), "70°")
    image.save(OUT_DIR / "case1.png")


def case2() -> None:
    image, draw = new_canvas()
    a, b, c = (380, 70), (120, 400), (640, 400)
    d = ((a[0] + b[0]) // 2, (a[1] + b[1]) // 2)
    e = ((a[0] + c[0]) // 2, (a[1] + c[1]) // 2)
    polygon(draw, [a, b, c], fill="#f0fdfa")
    draw.line([d, e], fill="#b45309", width=4)
    label(draw, (a[0] - 10, a[1] - 32), "A")
    label(draw, (b[0] - 28, b[1] + 8), "B")
    label(draw, (c[0] + 8, c[1] + 8), "C")
    label(draw, (d[0] - 28, d[1] - 8), "D")
    label(draw, (e[0] + 10, e[1] - 8), "E")
    label(draw, (330, 230), "9 m")
    label(draw, (175, 210), "16 m")
    image.save(OUT_DIR / "case2.png")


def case3() -> None:
    image, draw = new_canvas()
    p, q, r, s = (150, 360), (500, 360), (610, 150), (260, 150)
    polygon(draw, [p, q, r, s])
    draw.line([p, r], fill="#b45309", width=3)
    draw.line([q, s], fill="#b45309", width=3)
    o = ((p[0] + r[0]) // 2, (p[1] + r[1]) // 2)
    label(draw, (p[0] - 28, p[1] + 8), "P")
    label(draw, (q[0] + 8, q[1] + 8), "Q")
    label(draw, (r[0] + 8, r[1] - 28), "R")
    label(draw, (s[0] - 28, s[1] - 28), "S")
    label(draw, (o[0] + 8, o[1] - 8), "O")
    label(draw, (250, 300), "7 m")
    label(draw, (400, 300), "5 m")
    label(draw, (300, 372), "8 m")
    image.save(OUT_DIR / "case3.png")


def case4() -> None:
    image, draw = new_canvas()
    a, b, c, d = (150, 380), (560, 400), (640, 140), (180, 110)
    p = ((a[0] + b[0]) // 2, (a[1] + b[1]) // 2)
    q = ((b[0] + c[0]) // 2, (b[1] + c[1]) // 2)
    r = ((c[0] + d[0]) // 2, (c[1] + d[1]) // 2)
    s = ((d[0] + a[0]) // 2, (d[1] + a[1]) // 2)
    polygon(draw, [a, b, c, d], fill="#f8fafc")
    polygon(draw, [p, q, r, s], fill="#ffedd5")
    for point, name, offset in (
        (a, "A", (-28, 8)),
        (b, "B", (8, 8)),
        (c, "C", (8, -28)),
        (d, "D", (-28, -28)),
        (p, "P", (-8, 12)),
        (q, "Q", (10, 0)),
        (r, "R", (-8, -28)),
        (s, "S", (-28, 0)),
    ):
        label(draw, (point[0] + offset[0], point[1] + offset[1]), name)
    label(draw, (430, 300), "6 cm")
    label(draw, (560, 250), "8 cm")
    image.save(OUT_DIR / "case4.png")


def case5() -> None:
    image, draw = new_canvas()
    a, b, c, d = (380, 70), (560, 250), (380, 430), (200, 250)
    polygon(draw, [a, b, c, d], fill="#eef2ff")
    draw.line([a, c], fill="#b45309", width=3)
    draw.line([b, d], fill="#b45309", width=3)
    label(draw, (a[0] - 10, a[1] - 32), "A")
    label(draw, (b[0] + 10, b[1] - 8), "B")
    label(draw, (c[0] - 10, c[1] + 8), "C")
    label(draw, (d[0] - 32, d[1] - 8), "D")
    label(draw, (392, 230), "16 cm")
    label(draw, (330, 258), "12 cm")
    image.save(OUT_DIR / "case5.png")


def main() -> None:
    OUT_DIR.mkdir(parents=True, exist_ok=True)
    data = json.loads(JSON_PATH.read_text(encoding="utf-8"))
    case1()
    case2()
    case3()
    case4()
    case5()

    if ZIP_PATH.exists():
        ZIP_PATH.unlink()
    with zipfile.ZipFile(ZIP_PATH, "w", compression=zipfile.ZIP_DEFLATED) as zf:
        zf.write(JSON_PATH, arcname="cases.json")
        for index in range(1, 6):
            name = f"case{index}.png"
            zf.write(OUT_DIR / name, arcname=name)

    print(f"Wrote {ZIP_PATH} with {len(data['cases'])} cases")


if __name__ == "__main__":
    main()
