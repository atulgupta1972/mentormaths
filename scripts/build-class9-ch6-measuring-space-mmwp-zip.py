#!/usr/bin/env python3
"""Build the Class 9 Measuring Space MMWP figure zip: cases.json + case1.png …"""
from __future__ import annotations

import json
import math
import zipfile
from pathlib import Path

from PIL import Image, ImageDraw, ImageFont

ROOT = Path(__file__).resolve().parents[1]
OUT_DIR = ROOT / "samples" / "class9-ch6-measuring-space-mmwp"
ZIP_PATH = ROOT / "samples" / "class9-ch6-measuring-space-mmwp.zip"
JSON_PATH = OUT_DIR / "cases.json"


def font(size: int) -> ImageFont.FreeTypeFont | ImageFont.ImageFont:
    for path in (
        Path(r"C:\Windows\Fonts\arial.ttf"),
        Path("/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf"),
    ):
        if path.is_file():
            return ImageFont.truetype(str(path), size)
    return ImageFont.load_default()


def new_canvas(width: int = 860, height: int = 560) -> tuple[Image.Image, ImageDraw.ImageDraw]:
    image = Image.new("RGB", (width, height), "white")
    return image, ImageDraw.Draw(image)


def label(draw: ImageDraw.ImageDraw, xy: tuple[int, int], text: str, size: int = 22) -> None:
    draw.text(xy, text, fill="#0f172a", font=font(size))


def polygon(draw: ImageDraw.ImageDraw, points: list[tuple[int, int]], fill: str = "#ecfeff") -> None:
    draw.polygon(points, fill=fill, outline="#0f766e")
    draw.line(points + [points[0]], fill="#0f766e", width=4)


def case1() -> None:
    image, draw = new_canvas()
    a, b, c, d = (140, 400), (680, 400), (680, 160), (140, 160)
    polygon(draw, [a, b, c, d])
    label(draw, (a[0] - 28, a[1] + 8), "A")
    label(draw, (b[0] + 10, b[1] + 8), "B")
    label(draw, (c[0] + 10, c[1] - 28), "C")
    label(draw, (d[0] - 28, d[1] - 28), "D")
    label(draw, (370, 412), "16.5 m")
    label(draw, (70, 260), "8.0 m")
    label(draw, (250, 470), "Fencing Rs 20 per m", 20)
    label(draw, (250, 505), "Square tiles of side 0.5 m", 20)
    image.save(OUT_DIR / "case1.png")


def case2() -> None:
    image, draw = new_canvas()
    cx, cy, radius = 430, 280, 170
    draw.ellipse((cx - radius, cy - radius, cx + radius, cy + radius), outline="#0f766e", width=4)
    hexagon = []
    for index in range(6):
        angle = math.radians(-90 + index * 60)
        hexagon.append((int(cx + radius * math.cos(angle)), int(cy + radius * math.sin(angle))))
    draw.polygon(hexagon, outline="#b45309")
    draw.line(hexagon + [hexagon[0]], fill="#b45309", width=3)
    names = ["A", "B", "C", "D", "E", "F"]
    offsets = [(0, -32), (12, -8), (12, 4), (0, 10), (-28, 4), (-28, -8)]
    for point, name, offset in zip(hexagon, names, offsets):
        label(draw, (point[0] + offset[0], point[1] + offset[1]), name)
    p = hexagon[1]
    draw.line([(cx, cy), p], fill="#0f172a", width=2)
    draw.ellipse((cx - 4, cy - 4, cx + 4, cy + 4), fill="#0f172a")
    label(draw, (cx - 18, cy + 8), "O")
    label(draw, ((cx + p[0]) // 2 + 8, (cy + p[1]) // 2 - 8), "10.5 m")
    label(draw, (40, 40), "Take pi = 22/7", 20)
    label(draw, (40, 72), "Path decoration Rs 25 per m", 20)
    image.save(OUT_DIR / "case2.png")


def case3() -> None:
    image, draw = new_canvas()
    a, b, c = (180, 430), (680, 430), (430, 120)
    polygon(draw, [a, b, c], fill="#f0fdfa")
    label(draw, (a[0] - 28, a[1] + 6), "A")
    label(draw, (b[0] + 8, b[1] + 6), "B")
    label(draw, (c[0] - 8, c[1] - 32), "C")
    label(draw, (400, 448), "10.0 m")
    label(draw, (250, 250), "13.0 m")
    label(draw, (560, 250), "13.0 m")
    label(draw, (40, 40), "Turf Rs 30 per m2", 20)
    label(draw, (40, 72), "Fencing Rs 40 per m", 20)
    image.save(OUT_DIR / "case3.png")


def case4() -> None:
    image, draw = new_canvas(860, 620)
    a, b, c, d = (180, 500), (680, 500), (680, 280), (180, 280)
    polygon(draw, [a, b, c, d], fill="#ecfeff")
    draw.pieslice((180, 30, 680, 530), start=180, end=360, fill="#ffedd5", outline="#b45309", width=4)
    draw.line([d, c], fill="#0f766e", width=3)
    draw.line([(430, 280), (430, 30)], fill="#0f172a", width=2)
    label(draw, (a[0] - 28, a[1] + 8), "A")
    label(draw, (b[0] + 10, b[1] + 8), "B")
    label(draw, (c[0] + 10, c[1] - 8), "C")
    label(draw, (d[0] - 28, d[1] - 8), "D")
    label(draw, (438, 286), "O")
    label(draw, (438, 140), "14.0 m")
    label(draw, (390, 512), "28.0 m")
    label(draw, (110, 370), "14.0 m")
    label(draw, (40, 40), "Take pi = 22/7", 20)
    label(draw, (40, 72), "Paving Rs 12 per m2", 20)
    image.save(OUT_DIR / "case4.png")


def case5() -> None:
    image, draw = new_canvas(920, 580)
    a, b, c, d = (270, 440), (630, 440), (550, 185), (350, 185)
    cx, cy, radius = 450, 356, 198
    draw.ellipse((cx - radius, cy - radius, cx + radius, cy + radius), outline="#64748b", width=3)
    polygon(draw, [a, b, c, d], fill="#eef2ff")
    label(draw, (a[0] - 28, a[1] + 8), "A")
    label(draw, (b[0] + 10, b[1] + 8), "B")
    label(draw, (c[0] + 10, c[1] - 28), "C")
    label(draw, (d[0] - 28, d[1] - 28), "D")
    label(draw, (420, 458), "16.0 m")
    label(draw, (640, 300), "5.0 m")
    label(draw, (420, 128), "10.0 m")
    label(draw, (250, 300), "5.0 m")
    draw.line([(420, 428), (450, 428)], fill="#0f172a", width=3)
    draw.line([(420, 434), (450, 434)], fill="#0f172a", width=3)
    draw.line([(435, 177), (465, 177)], fill="#0f172a", width=3)
    draw.line([(435, 183), (465, 183)], fill="#0f172a", width=3)
    label(draw, (40, 40), "cyclic ABCD", 20)
    label(draw, (40, 72), "Turf Rs 40 per m2", 20)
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
