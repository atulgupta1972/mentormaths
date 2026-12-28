#!/usr/bin/env python3
"""Build the Class 9 Surface Areas and Volumes MMWP figure zip."""
from __future__ import annotations

import json
import math
import zipfile
from pathlib import Path

from PIL import Image, ImageDraw, ImageFont

ROOT = Path(__file__).resolve().parents[1]
OUT_DIR = ROOT / "samples" / "class9-p2-sav-mmwp"
ZIP_PATH = ROOT / "samples" / "class9-p2-sav-mmwp.zip"
JSON_PATH = OUT_DIR / "cases.json"


def font(size: int) -> ImageFont.FreeTypeFont | ImageFont.ImageFont:
    for path in (
        Path(r"C:\Windows\Fonts\arial.ttf"),
        Path("/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf"),
    ):
        if path.is_file():
            return ImageFont.truetype(str(path), size)
    return ImageFont.load_default()


def new_canvas(width: int = 900, height: int = 620) -> tuple[Image.Image, ImageDraw.ImageDraw]:
    image = Image.new("RGB", (width, height), "white")
    return image, ImageDraw.Draw(image)


def label(draw: ImageDraw.ImageDraw, xy: tuple[float, float], text: str, size: int = 22) -> None:
    draw.text((int(xy[0]), int(xy[1])), text, fill="#0f172a", font=font(size))


def polygon(draw: ImageDraw.ImageDraw, points: list[tuple[float, float]], fill: str) -> None:
    pts = [(int(x), int(y)) for x, y in points]
    draw.polygon(pts, fill=fill, outline="#0f766e")
    draw.line(pts + [pts[0]], fill="#0f766e", width=4)


def cuboid(
    draw: ImageDraw.ImageDraw,
    origin: tuple[int, int],
    length: int,
    height: int,
    depth: int,
) -> None:
    x, y = origin
    ox, oy = int(depth * 0.7), int(depth * 0.55)
    fl = (x, y + oy)
    fr = (x + length, y + oy)
    bl = (x + ox, y)
    br = (x + length + ox, y)
    fbl = (x, y + oy + height)
    fbr = (x + length, y + oy + height)
    bbr = (x + length + ox, y + height)
    polygon(draw, [fl, fr, fbr, fbl], "#ecfeff")
    polygon(draw, [fl, bl, br, fr], "#f0fdfa")
    polygon(draw, [fr, br, bbr, fbr], "#fff7ed")
    label(draw, ((fl[0] + fr[0]) / 2 - 24, fbr[1] + 16), "25 cm")
    label(draw, (fl[0] - 70, (fl[1] + fbr[1]) / 2 - 10), "12 cm")
    label(draw, (fr[0] + ox + 12, (fr[1] + fbr[1]) / 2 - 12), "16 cm")


def ellipse(draw: ImageDraw.ImageDraw, box: tuple[int, int, int, int], fill: str, outline: str = "#0f766e") -> None:
    draw.ellipse(box, fill=fill, outline=outline, width=4)


def cylinder(draw: ImageDraw.ImageDraw, cx: int, top: int, rx: int, ry: int, height: int) -> None:
    left, right = cx - rx, cx + rx
    bottom = top + height
    draw.rectangle((left, top + ry, right, bottom), fill="#e0f2fe")
    draw.line((left, top + ry, left, bottom + ry), fill="#0f766e", width=4)
    draw.line((right, top + ry, right, bottom + ry), fill="#0f766e", width=4)
    ellipse(draw, (left, bottom, right, bottom + 2 * ry), "#bae6fd")
    ellipse(draw, (left, top, right, top + 2 * ry), "#f0f9ff")
    draw.arc((left, bottom, right, bottom + 2 * ry), 0, 180, fill="#0f766e", width=4)


def case1() -> None:
    image, draw = new_canvas()
    cuboid(draw, (180, 150), 320, 140, 170)
    label(draw, (40, 36), "Wrap Rs 2 per cm2", 22)
    image.save(OUT_DIR / "case1.png")


def case2() -> None:
    image, draw = new_canvas()
    cylinder(draw, 430, 150, 150, 42, 280)
    draw.line((430, 192, 580, 192), fill="#b45309", width=3)
    label(draw, (470, 160), "r = 7 cm")
    label(draw, (600, 300), "h = 10 cm")
    label(draw, (40, 36), "Take pi = 22/7", 22)
    label(draw, (40, 68), "Label print Rs 5 per 10 cm2", 22)
    image.save(OUT_DIR / "case2.png")


def case3() -> None:
    image, draw = new_canvas()
    cylinder(draw, 430, 140, 170, 46, 300)
    draw.line((430, 186, 600, 186), fill="#b45309", width=3)
    label(draw, (470, 152), "r = 7 m")
    label(draw, (620, 300), "h = 4 m")
    label(draw, (40, 36), "Take pi = 22/7", 22)
    label(draw, (40, 68), "1 m3 = 1000 litres", 22)
    label(draw, (40, 100), "Tanker 8000 litres", 22)
    image.save(OUT_DIR / "case3.png")


def case4() -> None:
    image, draw = new_canvas(920, 660)
    apex = (430, 80)
    left, right = (220, 430), (640, 430)
    centre = (430, 430)
    draw.polygon([apex, left, right], fill="#ffedd5", outline="#0f766e")
    draw.line([apex, left, right, apex], fill="#0f766e", width=4)
    ellipse(draw, (220, 400, 640, 460), "#fed7aa")
    draw.line([apex, centre], fill="#b45309", width=3)
    draw.line([centre, right], fill="#b45309", width=3)
    draw.line((430, 414, 446, 414), fill="#0f172a", width=2)
    draw.line((446, 414, 446, 430), fill="#0f172a", width=2)
    label(draw, (apex[0] - 8, apex[1] - 32), "V")
    label(draw, (centre[0] - 22, centre[1] + 8), "O")
    label(draw, (right[0] + 8, right[1] - 8), "A")
    label(draw, (500, 400), "7 m")
    label(draw, (444, 240), "24 m")
    label(draw, (40, 36), "Take pi = 22/7", 22)
    label(draw, (40, 68), "Canvas Rs 40 per m2", 22)
    image.save(OUT_DIR / "case4.png")


def case5() -> None:
    image, draw = new_canvas()
    cx, cy, r = 430, 250, 180
    draw.pieslice((cx - r, cy - r, cx + r, cy + r), 0, 180, fill="#dbeafe", outline="#0f766e", width=4)
    ellipse(draw, (cx - r, cy - 36, cx + r, cy + 36), "#eff6ff")
    draw.line((cx, cy, cx + r, cy), fill="#b45309", width=3)
    draw.ellipse((cx - 4, cy - 4, cx + 4, cy + 4), fill="#0f172a")
    label(draw, (cx - 22, cy - 28), "O")
    label(draw, (cx + r + 8, cy - 10), "A")
    label(draw, (cx + 50, cy + 10), "21 cm")
    label(draw, (40, 36), "Take pi = 22/7", 22)
    label(draw, (40, 68), "Tinning Rs 2 per cm2", 22)
    image.save(OUT_DIR / "case5.png")


def verify_answers() -> None:
    data = json.loads(JSON_PATH.read_text(encoding="utf-8"))
    expected = {
        ("Festival sweet box wrap", "(i)"): 25 * 16,
        ("Festival sweet box wrap", "(ii)"): 2 * (25 * 16 + 16 * 12 + 12 * 25),
        ("Festival sweet box wrap", "(iii)"): 2 * (25 * 16 + 16 * 12 + 12 * 25) * 2,
        ("Festival sweet box wrap", "(iv)"): 25 * 16 * 12,
        ("Shop cylindrical sweet tin", "(i)"): 2 * 22 / 7 * 7 * 10,
        ("Shop cylindrical sweet tin", "(ii)"): 2 * 22 / 7 * 7 * (7 + 10),
        ("Shop cylindrical sweet tin", "(iii)"): (2 * 22 / 7 * 7 * 10) / 10 * 5,
        ("Shop cylindrical sweet tin", "(iv)"): 22 / 7 * 7 * 7 * 10,
        ("School overhead water tank", "(i)"): 22 / 7 * 7 * 7 * 4,
        ("School overhead water tank", "(ii)"): 22 / 7 * 7 * 7 * 4 * 1000,
        ("School overhead water tank", "(iii)"): 22 / 7 * 7 * 7 * 4 * 1000 / 8000,
        ("Sports day conical tent", "(i)"): math.sqrt(7**2 + 24**2),
        ("Sports day conical tent", "(ii)"): 22 / 7 * 7 * 25,
        ("Sports day conical tent", "(iii)"): 22 / 7 * 7 * 25 * 40,
        ("Sports day conical tent", "(iv)"): (1 / 3) * 22 / 7 * 7 * 7 * 24,
        ("Kitchen hemispherical bowl", "(i)"): 2 * 22 / 7 * 21 * 21,
        ("Kitchen hemispherical bowl", "(ii)"): 22 / 7 * 21 * 21,
        ("Kitchen hemispherical bowl", "(iii)"): (2 / 3) * 22 / 7 * 21**3,
        ("Kitchen hemispherical bowl", "(iv)"): 2 * 22 / 7 * 21 * 21 * 2,
    }
    for case in data["cases"]:
        blanks = 0
        for part in case["parts"]:
            blanks += part["question"].count("____")
            if part["question"].count("____") != 1:
                raise SystemExit(f"{case['title']} {part['label']} must have exactly one blank")
            if part["answer_format"] != "integer" or not str(part["correct_answer"]).isdigit():
                raise SystemExit(f"{case['title']} {part['label']} is not an integer answer")
            if not str(part["explanation"]).rstrip(".").endswith(str(part["correct_answer"])):
                raise SystemExit(f"{case['title']} {part['label']} explanation must end with the answer")
            key = (case["title"], part["label"])
            got = expected[key]
            if abs(got - int(part["correct_answer"])) > 1e-9:
                raise SystemExit(f"{key} expected {got}, json has {part['correct_answer']}")
        if blanks < 3:
            raise SystemExit(f"{case['title']} needs 3 or 4 parts")
        if not case["stem"].startswith("In the figure,"):
            raise SystemExit(f"{case['title']} stem must start with In the figure,")
    print("Answer checks passed")


def main() -> None:
    OUT_DIR.mkdir(parents=True, exist_ok=True)
    verify_answers()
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

    print(f"Wrote {ZIP_PATH}")


if __name__ == "__main__":
    main()
