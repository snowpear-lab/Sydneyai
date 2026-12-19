import asyncio
import os
import shutil
import subprocess
import time
from pathlib import Path
from playwright.async_api import async_playwright

FPS = 60
DURATION_SEC = 18.0
TOTAL_FRAMES = int(FPS * DURATION_SEC)  # 1080 frames
WORKERS = 6

ROOT = Path(r"d:\33054\Sydneyai\promo-video")
STAGE_HTML = ROOT / "stage.html"
OUT_MP4 = ROOT / "bsxai-promo-1080p.mp4"

SCRATCH = Path(r"C:\Users\33054\.gemini\antigravity\brain\a5c41abe-6183-42af-85fe-61399461836d\scratch\promo_build")
FRAMES_DIR = SCRATCH / "frames"
AUDIO_WAV = SCRATCH / "bgm_master.wav"
FFMPEG_EXE = r"C:\Users\33054\AppData\Local\Microsoft\WinGet\Packages\Gyan.FFmpeg_Microsoft.Winget.Source_8wekyb3d8bbwe\ffmpeg-9.0.2-full_build\bin\ffmpeg.exe"


async def render_worker(context, worker_id: int, frame_indices: list[int]):
    page = await context.new_page()
    await page.goto(STAGE_HTML.as_uri(), wait_until="load")
    await page.evaluate("document.fonts.ready")
    for f_idx in frame_indices:
        await page.evaluate(f"window.setFrame({f_idx})")
        out_jpg = FRAMES_DIR / f"f_{f_idx:04d}.jpg"
        await page.screenshot(path=str(out_jpg), type="jpeg", quality=96)
    await page.close()


async def main():
    t0 = time.time()
    if FRAMES_DIR.exists():
        shutil.rmtree(FRAMES_DIR)
    FRAMES_DIR.mkdir(parents=True, exist_ok=True)
    ROOT.mkdir(parents=True, exist_ok=True)
    if not AUDIO_WAV.exists():
        subprocess.run(["python", str(ROOT / "generate_audio.py")], check=True)

    if not os.path.exists(FFMPEG_EXE):
        ffmpeg_bin = "ffmpeg"
    else:
        ffmpeg_bin = FFMPEG_EXE

    chrome_exe = r"C:\Program Files\Google\Chrome\Application\chrome.exe"
    launch_kwargs = {"headless": True}
    if os.path.exists(chrome_exe):
        launch_kwargs["executable_path"] = chrome_exe

    print(f"Rendering {TOTAL_FRAMES} frames @ {FPS}fps (1920x1080) across {WORKERS} workers...")
    async with async_playwright() as p:
        browser = await p.chromium.launch(**launch_kwargs)
        context = await browser.new_context(viewport={"width": 1920, "height": 1080}, device_scale_factor=1)

        buckets = [list(range(w, TOTAL_FRAMES, WORKERS)) for w in range(WORKERS)]
        await asyncio.gather(*(render_worker(context, w, buckets[w]) for w in range(WORKERS)))
        await browser.close()

    t_render = time.time() - t0
    print(f"Frames rendered in {t_render:.1f}s. Encoding H.264 + AAC MP4 via FFmpeg...")

    cmd = [
        ffmpeg_bin,
        "-y",
        "-framerate", str(FPS),
        "-i", str(FRAMES_DIR / "f_%04d.jpg"),
        "-i", str(AUDIO_WAV),
        "-c:v", "libx264",
        "-vf", "scale=in_range=pc:out_range=tv,format=yuv420p",
        "-colorspace", "bt709",
        "-color_primaries", "bt709",
        "-color_trc", "bt709",
        "-preset", "slow",
        "-crf", "16",
        "-r", str(FPS),
        "-c:a", "aac",
        "-b:a", "256k",
        "-ar", "48000",
        "-movflags", "+faststart",
        "-shortest",
        str(OUT_MP4),
    ]
    subprocess.run(cmd, check=True)
    sz_mb = OUT_MP4.stat().st_size / (1024 * 1024)
    print(f"Done! Output: {OUT_MP4} ({sz_mb:.2f} MB) in {time.time() - t0:.1f}s total.")


if __name__ == "__main__":
    asyncio.run(main())
