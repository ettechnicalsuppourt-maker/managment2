#!/usr/bin/env python3
"""
Dynamic Visual Card Detector for Engineering Tracks MXC Dashboard Screenshots.

Detects individual lecture card boundaries, colored circular badges (yellow/green/red),
and the page-level date header without assuming fixed row/column coordinates or fixed
image dimensions. Works across varying resolutions, aspect ratios, and card counts.

Outputs structured JSON to stdout.
"""

import argparse
import colorsys
import json
import math
import os
import subprocess
import sys
import tempfile
from collections import deque
from typing import Any, Dict, List, Optional, Tuple

from PIL import Image

# Guard against decompression bombs on untrusted image uploads (~40 MP cap)
Image.MAX_IMAGE_PIXELS = 40_000_000


def classify_badge_color(r: int, g: int, b: int) -> Optional[str]:
    """Classify a saturated pixel into one of the MXC badge color families."""
    h, s, v = colorsys.rgb_to_hsv(r / 255.0, g / 255.0, b / 255.0)
    h_deg = h * 360.0

    # Ignore desaturated greys/whites/blacks or very dark pixels
    if s < 0.42 or v < 0.35:
        return None

    # Red badge (last lecture): hue near 0 or 360
    if h_deg <= 18 or h_deg >= 340:
        return "red"

    # Yellow / amber / gold badge (regular lecture): hue ~32..65
    if 32 <= h_deg <= 68:
        return "yellow"

    # Green badge (first lecture): hue ~90..155
    if 90 <= h_deg <= 155:
        return "green"

    return None


def detect_circular_badges(img: Image.Image) -> List[Dict[str, Any]]:
    """
    Detect colored circular numerical badges in the screenshot using connected-component
    analysis on color-masked pixels. Filters out rectangular buttons (like green/blue
    toolbar buttons) by checking aspect ratio and circular fill ratio.
    """
    w, h = img.size
    # Downscale very large screenshots for fast connected-component analysis, keeping scale
    max_dim = 1400
    scale = 1.0
    if max(w, h) > max_dim:
        scale = max_dim / float(max(w, h))
        work = img.resize((int(w * scale), int(h * scale)), Image.Resampling.BILINEAR)
    else:
        work = img

    ww, wh = work.size
    pixels = work.load()

    # Build grid of color labels
    labels = [[None] * ww for _ in range(wh)]
    for y in range(wh):
        for x in range(ww):
            r, g, b = pixels[x, y][:3]
            c = classify_badge_color(r, g, b)
            if c is not None:
                labels[y][x] = c

    visited = [[False] * ww for _ in range(wh)]
    badges: List[Dict[str, Any]] = []

    # Expected badge diameter relative to image width: ~1.2% to 7% of width, min 10px
    min_diam = max(10, int(ww * 0.011))
    max_diam = max(24, int(ww * 0.085))

    for y in range(wh):
        for x in range(ww):
            color = labels[y][x]
            if color is None or visited[y][x]:
                continue

            # BFS flood fill
            q = deque([(x, y)])
            visited[y][x] = True
            min_x = max_x = x
            min_y = max_y = y
            count = 0

            while q:
                cx, cy = q.popleft()
                count += 1
                if cx < min_x:
                    min_x = cx
                if cx > max_x:
                    max_x = cx
                if cy < min_y:
                    min_y = cy
                if cy > max_y:
                    max_y = cy

                for nx, ny in ((cx + 1, cy), (cx - 1, cy), (cx, cy + 1), (cx, cy - 1)):
                    if 0 <= nx < ww and 0 <= ny < wh and not visited[ny][nx] and labels[ny][nx] == color:
                        visited[ny][nx] = True
                        q.append((nx, ny))

            bw = max_x - min_x + 1
            bh = max_y - min_y + 1

            if bw < min_diam or bh < min_diam or bw > max_diam or bh > max_diam:
                continue

            aspect = bw / float(bh)
            if not (0.72 <= aspect <= 1.38):
                # Reject rectangular toolbar buttons (e.g. wide green button)
                continue

            bbox_area = bw * bh
            fill_ratio = count / float(bbox_area)
            # Circle has area ~0.785 of bbox; white digits inside reduce filled pixels to ~0.42-0.88
            if not (0.38 <= fill_ratio <= 0.90):
                continue

            # Map back to original image coordinates
            inv = 1.0 / scale
            ox = int(round(min_x * inv))
            oy = int(round(min_y * inv))
            ow = int(round(bw * inv))
            oh = int(round(bh * inv))

            badges.append({
                "x": ox,
                "y": oy,
                "w": ow,
                "h": oh,
                "cx": ox + ow / 2.0,
                "cy": oy + oh / 2.0,
                "color": color,
                "fill_ratio": round(fill_ratio, 3),
            })

    return badges


def is_border_pixel(r: int, g: int, b: int) -> bool:
    """Detect light/medium grey card border pixels (non-saturated, luminance 170..244)."""
    if max(r, g, b) - min(r, g, b) > 18:
        return False
    lum = (r + g + b) / 3.0
    return 170 <= lum <= 245


def find_card_box_around_badge(
    pixels: Any,
    w: int,
    h: int,
    badge: Dict[str, Any],
    fallback_w: int,
    fallback_h: int,
) -> Dict[str, int]:
    """
    Expand outward from a detected circular badge to locate the exact card border rectangle
    (left, top, right, bottom). Falls back cleanly to grid-derived dimensions if borders
    are faint or compressed.
    """
    bx, by, bw, bh = badge["x"], badge["y"], badge["w"], badge["h"]
    cy = int(badge["cy"])

    # 1. Scan left from badge to find left vertical border of the card
    max_left_scan = max(int(bw * 3.5), 40)
    left_x = max(0, bx - max_left_scan)
    found_left = None
    for x in range(bx - 2, max(0, bx - max_left_scan), -1):
        # Check a small vertical column of pixels around cy to confirm a vertical border line
        hits = 0
        span = max(8, bh)
        for dy in range(-span // 2, span // 2 + 1, 2):
            yy = min(h - 1, max(0, cy + dy))
            r, g, b = pixels[x, yy][:3]
            if is_border_pixel(r, g, b):
                hits += 1
        if hits >= max(4, (span // 2) * 0.65):
            found_left = x
            break

    # 2. Scan up from badge to find top horizontal border of the card
    max_up_scan = max(int(bh * 3.0), 40)
    found_top = None
    probe_x_start = (found_left + 4) if found_left is not None else bx
    probe_x_end = min(w - 1, probe_x_start + max(30, bw * 2))
    for y in range(by - 2, max(0, by - max_up_scan), -1):
        hits = 0
        total = 0
        for xx in range(probe_x_start, probe_x_end, 2):
            total += 1
            r, g, b = pixels[xx, y][:3]
            if is_border_pixel(r, g, b):
                hits += 1
        if total > 0 and hits / float(total) >= 0.65:
            found_top = y
            break

    # 3. Scan down from badge to find bottom horizontal border of the card
    min_down_offset = max(int(fallback_h * 0.55), bh * 2)
    max_down_scan = max(int(fallback_h * 1.45), bh * 6, 90)
    found_bottom = None
    for y in range(by + min_down_offset, min(h - 1, by + bh + max_down_scan)):
        hits = 0
        total = 0
        for xx in range(probe_x_start, probe_x_end, 2):
            total += 1
            r, g, b = pixels[xx, y][:3]
            if is_border_pixel(r, g, b):
                hits += 1
        if total > 0 and hits / float(total) >= 0.65:
            found_bottom = y
            break

    # 4. Scan right along the card interior to find right vertical border
    found_right = None
    if found_top is not None and found_bottom is not None:
        mid_y_start = found_top + 6
        mid_y_end = found_bottom - 6
        min_card_w = max(int(fallback_w * 0.65), int(bw * 4.5), 100)
        max_card_w = min(w - 1, (found_left or bx) + int(fallback_w * 1.15))
        for x in range((found_left or bx) + min_card_w, max_card_w):
            hits = 0
            total = 0
            for yy in range(mid_y_start, mid_y_end, 3):
                total += 1
                r, g, b = pixels[x, yy][:3]
                if is_border_pixel(r, g, b):
                    hits += 1
            if total > 0 and hits / float(total) >= 0.70:
                found_right = x
                break

    # Apply fallbacks if any edge was not cleanly detected
    x1 = found_left if found_left is not None else max(0, bx - int(bw * 0.8))
    y1 = found_top if found_top is not None else max(0, by - int(bh * 0.65))
    y2 = found_bottom if found_bottom is not None else min(h - 1, y1 + fallback_h)
    x2 = found_right if found_right is not None else min(w - 1, x1 + fallback_w)

    return {
        "x": int(x1),
        "y": int(y1),
        "w": int(max(10, x2 - x1)),
        "h": int(max(10, y2 - y1)),
    }


def cluster_rows_and_sort_rtl(cards: List[Dict[str, Any]]) -> List[Dict[str, Any]]:
    """
    Group detected cards into visual rows using Y-center proximity (no fixed row count)
    and sort rows top-to-bottom, and cards within each row right-to-left (Arabic RTL).
    """
    if not cards:
        return []

    avg_h = sum(c["bbox"]["h"] for c in cards) / float(len(cards))
    row_threshold = max(18.0, avg_h * 0.55)

    sorted_by_y = sorted(cards, key=lambda c: c["bbox"]["y"] + c["bbox"]["h"] / 2.0)
    rows: List[List[Dict[str, Any]]] = []

    for card in sorted_by_y:
        cy = card["bbox"]["y"] + card["bbox"]["h"] / 2.0
        placed = False
        for row in rows:
            row_cy = sum(r["bbox"]["y"] + r["bbox"]["h"] / 2.0 for r in row) / float(len(row))
            if abs(cy - row_cy) <= row_threshold:
                row.append(card)
                placed = True
                break
        if not placed:
            rows.append([card])

    # Sort each row right-to-left (descending x)
    ordered: List[Dict[str, Any]] = []
    for row_idx, row in enumerate(rows):
        row.sort(key=lambda c: c["bbox"]["x"], reverse=True)
        for col_idx, card in enumerate(row):
            card["row_index"] = row_idx
            card["col_index_rtl"] = col_idx
            card["card_index"] = len(ordered) + 1
            ordered.append(card)

    return ordered


def estimate_grid_dimensions(badges: List[Dict[str, Any]], img_w: int, img_h: int) -> Tuple[int, int]:
    """Estimate typical card width and height from inter-badge spacing."""
    if len(badges) < 2:
        return (int(img_w * 0.24), int(img_h * 0.14))

    xs = sorted(b["cx"] for b in badges)
    ys = sorted(b["cy"] for b in badges)

    # Distinct column gaps
    dx_gaps = [xs[i + 1] - xs[i] for i in range(len(xs) - 1) if (xs[i + 1] - xs[i]) > img_w * 0.12]
    dy_gaps = [ys[i + 1] - ys[i] for i in range(len(ys) - 1) if (ys[i + 1] - ys[i]) > img_h * 0.08]

    est_w = int(min(dx_gaps) * 0.94) if dx_gaps else int(img_w * 0.24)
    est_h = int(min(dy_gaps) * 0.88) if dy_gaps else int(img_h * 0.14)

    return (max(120, est_w), max(55, est_h))


def detect_cards(image_path: str) -> Dict[str, Any]:
    """Run full dynamic visual card detection on a screenshot."""
    img = Image.open(image_path).convert("RGB")
    w, h = img.size
    pixels = img.load()

    badges = detect_circular_badges(img)
    est_w, est_h = estimate_grid_dimensions(badges, w, h)

    cards: List[Dict[str, Any]] = []
    for badge in badges:
        bbox = find_card_box_around_badge(pixels, w, h, badge, est_w, est_h)
        cards.append({
            "bbox": bbox,
            "badge": {
                "x": badge["x"],
                "y": badge["y"],
                "w": badge["w"],
                "h": badge["h"],
                "color": badge["color"],
            },
        })

    ordered_cards = cluster_rows_and_sort_rtl(cards)

    # Determine page-level header region (above top-most card)
    if ordered_cards:
        min_card_y = min(c["bbox"]["y"] for c in ordered_cards)
        header_h = max(30, min_card_y)
    else:
        header_h = int(h * 0.25)

    # Compute detected row/column counts (purely informational, never hardcoded)
    row_count = len({c["row_index"] for c in ordered_cards}) if ordered_cards else 0
    max_cols = max((c["col_index_rtl"] + 1 for c in ordered_cards), default=0)

    return {
        "image_width": w,
        "image_height": h,
        "header_bbox": {"x": 0, "y": 0, "w": w, "h": header_h},
        "detected_cards_count": len(ordered_cards),
        "detected_rows": row_count,
        "detected_max_columns": max_cols,
        "cards": ordered_cards,
    }


def run_windows_ocr_on_crops(image_path: str, detection: Dict[str, Any]) -> Dict[str, Any]:
    """
    Optional local OCR fallback using Windows native Windows.Media.Ocr (ar-SA + en-US).
    Crops the header and each detected card (upscaled 2.5x for crisp OCR) and returns
    raw OCR text per card + header text.
    """
    if sys.platform != "win32":
        return {"header_text": "", "cards_ocr": []}

    img = Image.open(image_path).convert("RGB")
    with tempfile.TemporaryDirectory(prefix="mxc_ocr_") as tmpdir:
        manifest: List[Dict[str, Any]] = []

        # Save upscaled header crop
        hb = detection["header_bbox"]
        header_crop = img.crop((hb["x"], hb["y"], hb["x"] + hb["w"], hb["y"] + hb["h"]))
        header_crop = header_crop.resize((header_crop.width * 2, header_crop.height * 2), Image.Resampling.LANCZOS)
        header_file = os.path.join(tmpdir, "header.png")
        header_crop.save(header_file)
        manifest.append({"key": "header", "path": header_file})

        for card in detection["cards"]:
            idx = card["card_index"]
            cb = card["bbox"]
            # Crop full card text area (excluding left circular badge slightly so text OCR is cleaner)
            card_crop = img.crop((cb["x"], cb["y"], cb["x"] + cb["w"], cb["y"] + cb["h"]))
            card_crop = card_crop.resize((card_crop.width * 3, card_crop.height * 3), Image.Resampling.LANCZOS)
            card_file = os.path.join(tmpdir, f"card_{idx}.png")
            card_crop.save(card_file)
            manifest.append({"key": f"card_{idx}", "path": card_file})

            # Crop badge separately for reliable digit OCR
            bb = card["badge"]
            pad = 4
            bx1 = max(0, bb["x"] - pad)
            by1 = max(0, bb["y"] - pad)
            bx2 = min(img.width, bb["x"] + bb["w"] + pad)
            by2 = min(img.height, bb["y"] + bb["h"] + pad)
            badge_crop = img.crop((bx1, by1, bx2, by2))
            badge_crop = badge_crop.resize((badge_crop.width * 4, badge_crop.height * 4), Image.Resampling.LANCZOS)
            badge_file = os.path.join(tmpdir, f"badge_{idx}.png")
            badge_crop.save(badge_file)
            manifest.append({"key": f"badge_{idx}", "path": badge_file})

        manifest_path = os.path.join(tmpdir, "manifest.json")
        with open(manifest_path, "w", encoding="utf-8") as f:
            json.dump(manifest, f)

        ps_script = r"""
param([string]$ManifestPath)
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8
Add-Type -AssemblyName System.Runtime.WindowsRuntime

$asTaskGeneric = ([System.WindowsRuntimeSystemExtensions].GetMethods() | Where-Object {
    $_.Name -eq 'AsTask' -and $_.GetParameters().Count -eq 1 -and $_.GetParameters()[0].ParameterType.Name -eq 'IAsyncOperation`1'
})[0]

function Await($WinRtTask, $ResultType) {
    $asTask = $asTaskGeneric.MakeGenericMethod($ResultType)
    $netTask = $asTask.Invoke($null, @($WinRtTask))
    $netTask.Wait(-1) | Out-Null
    $netTask.Result
}

[Windows.Storage.StorageFile, Windows.Storage, ContentType=WindowsRuntime] | Out-Null
[Windows.Graphics.Imaging.BitmapDecoder, Windows.Graphics.Imaging, ContentType=WindowsRuntime] | Out-Null
[Windows.Graphics.Imaging.SoftwareBitmap, Windows.Graphics.Imaging, ContentType=WindowsRuntime] | Out-Null
[Windows.Media.Ocr.OcrEngine, Windows.Foundation, ContentType=WindowsRuntime] | Out-Null
[Windows.Media.Ocr.OcrResult, Windows.Foundation, ContentType=WindowsRuntime] | Out-Null
[Windows.Globalization.Language, Windows.Globalization, ContentType=WindowsRuntime] | Out-Null

$arEngine = [Windows.Media.Ocr.OcrEngine]::TryCreateFromLanguage([Windows.Globalization.Language]::new("ar-SA"))
$enEngine = [Windows.Media.Ocr.OcrEngine]::TryCreateFromLanguage([Windows.Globalization.Language]::new("en-US"))

$items = Get-Content -Raw -Path $ManifestPath -Encoding UTF8 | ConvertFrom-Json
$out = @{}

foreach ($item in $items) {
    $file = Await ([Windows.Storage.StorageFile]::GetFileFromPathAsync($item.path)) ([Windows.Storage.StorageFile])
    $stream = Await ($file.OpenAsync([Windows.Storage.FileAccessMode]::Read)) ([Windows.Storage.Streams.IRandomAccessStream])
    $decoder = Await ([Windows.Graphics.Imaging.BitmapDecoder]::CreateAsync($stream)) ([Windows.Graphics.Imaging.BitmapDecoder])
    $bitmap = Await ($decoder.GetSoftwareBitmapAsync()) ([Windows.Graphics.Imaging.SoftwareBitmap])
    $stream.Dispose()

    $arLines = @()
    if ($arEngine -ne $null) {
        $arRes = Await ($arEngine.RecognizeAsync($bitmap)) ([Windows.Media.Ocr.OcrResult])
        foreach ($line in $arRes.Lines) { $arLines += $line.Text }
    }
    $enLines = @()
    if ($enEngine -ne $null) {
        $enRes = Await ($enEngine.RecognizeAsync($bitmap)) ([Windows.Media.Ocr.OcrResult])
        foreach ($line in $enRes.Lines) { $enLines += $line.Text }
    }
    $out[$item.key] = @{ ar = $arLines; en = $enLines }
}

$out | ConvertTo-Json -Depth 5 -Compress
"""
        ps_file = os.path.join(tmpdir, "ocr.ps1")
        with open(ps_file, "w", encoding="utf-8") as f:
            f.write(ps_script)

        proc = subprocess.run(
            ["powershell", "-NoProfile", "-ExecutionPolicy", "Bypass", "-File", ps_file, manifest_path],
            capture_output=True,
            text=True,
            encoding="utf-8",
            timeout=90,
        )
        if proc.returncode != 0 or not proc.stdout.strip():
            return {"header_text": "", "cards_ocr": [], "ocr_error": proc.stderr.strip()}

        raw = json.loads(proc.stdout.strip())
        header_entry = raw.get("header", {})
        cards_ocr = []
        for card in detection["cards"]:
            idx = card["card_index"]
            cards_ocr.append({
                "card_index": idx,
                "card_ocr": raw.get(f"card_{idx}", {"ar": [], "en": []}),
                "badge_ocr": raw.get(f"badge_{idx}", {"ar": [], "en": []}),
            })

        return {
            "header_ocr": header_entry,
            "cards_ocr": cards_ocr,
        }


def main() -> None:
    parser = argparse.ArgumentParser(description="Detect MXC lecture cards in a screenshot.")
    parser.add_argument("image_path", help="Path to the MXC screenshot image")
    parser.add_argument("--ocr", action="store_true", help="Also run local Windows OCR on detected crops")
    args = parser.parse_args()

    if not os.path.isfile(args.image_path):
        print(json.dumps({"error": f"Image file not found: {args.image_path}"}))
        sys.exit(1)

    result = detect_cards(args.image_path)
    if args.ocr:
        result["ocr"] = run_windows_ocr_on_crops(args.image_path, result)

    print(json.dumps(result, ensure_ascii=False))


if __name__ == "__main__":
    main()
