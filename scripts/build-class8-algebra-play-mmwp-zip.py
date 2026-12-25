#!/usr/bin/env python3
"""Build the Class 8 Algebra Play MMWP figure zip: cases.json + case1.png …"""
from __future__ import annotations

import json
import zipfile
from pathlib import Path

from PIL import Image, ImageDraw, ImageFont

ROOT = Path(__file__).resolve().parents[1]
OUT_DIR = ROOT / "samples" / "class8-p2-ch6-algebra-play-mmwp"
ZIP_PATH = ROOT / "samples" / "class8-p2-ch6-algebra-play-mmwp.zip"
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


def box(draw: ImageDraw.ImageDraw, xy: tuple[int, int, int, int], fill: str = "#ecfeff") -> None:
    draw.rounded_rectangle(xy, radius=12, fill=fill, outline="#0f766e", width=3)


def case1() -> None:
    image, draw = new_canvas()
    label(draw, (40, 30), "School book stall", 26)
    for index in range(4):
        left = 70 + index * 140
        box(draw, (left, 120, left + 110, 250))
        label(draw, (left + 38, 165), "x", 28)
    label(draw, (70, 280), "4 identical notebooks", 20)
    box(draw, (70, 340, 360, 430), "#fff7ed")
    label(draw, (95, 370), "Packing Rs 18", 22)
    box(draw, (400, 340, 760, 430), "#f0fdfa")
    label(draw, (430, 370), "Total bill Rs 98", 22)
    image.save(OUT_DIR / "case1.png")


def case2() -> None:
    image, draw = new_canvas()
    label(draw, (40, 24), "Each box = sum of the two boxes below", 20)
    boxes = [
        ((360, 80, 500, 170), "40"),
        ((250, 220, 390, 310), "?"),
        ((470, 220, 610, 310), "?"),
        ((140, 370, 280, 460), "9"),
        ((360, 370, 500, 460), "?"),
        ((580, 370, 720, 460), "7"),
    ]
    for rect, text in boxes:
        box(draw, rect, "#eef2ff" if text == "?" else "#ecfeff")
        label(draw, (rect[0] + 52, rect[1] + 28), text, 28)
    image.save(OUT_DIR / "case2.png")


def case3() -> None:
    image, draw = new_canvas()
    box(draw, (50, 80, 400, 460), "#ecfeff")
    box(draw, (460, 80, 810, 460), "#fff7ed")
    label(draw, (170, 110), "Plan A", 28)
    label(draw, (580, 110), "Plan B", 28)
    label(draw, (90, 200), "Admission Rs 200", 22)
    label(draw, (90, 260), "Rs 40 per month", 22)
    label(draw, (500, 200), "Admission Rs 80", 22)
    label(draw, (500, 260), "Rs 55 per month", 22)
    image.save(OUT_DIR / "case3.png")


def case4() -> None:
    image, draw = new_canvas()
    label(draw, (40, 30), "2 by 2 calendar grid", 26)
    cells = [(220, 120), (420, 120), (220, 300), (420, 300)]
    for left, top in cells:
        box(draw, (left, top, left + 160, top + 140), "#f8fafc")
        label(draw, (left + 68, top + 48), "?", 32)
    label(draw, (220, 470), "Sum of the four dates = 92", 22)
    label(draw, (40, 500), "Right = left + 1; below = above + 7", 18)
    image.save(OUT_DIR / "case4.png")


def case5() -> None:
    image, draw = new_canvas()
    box(draw, (60, 90, 400, 360), "#ecfeff")
    box(draw, (460, 90, 800, 360), "#fff7ed")
    label(draw, (180, 120), "Plot A", 26)
    label(draw, (580, 120), "Plot B", 26)
    label(draw, (120, 210), "(x+3)/4 ha", 24)
    label(draw, (530, 210), "(x-1)/2 ha", 24)
    label(draw, (60, 400), "Total area 10 hectares", 22)
    label(draw, (60, 445), "Yield 8 quintals per hectare", 22)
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
