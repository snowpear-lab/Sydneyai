import os
import wave
import numpy as np
from scipy import signal

SR = 48000
DURATION = 18.00
N_SAMPLES = int(SR * DURATION)
BEAT = 0.45  # 133.333 BPM -> 40 beats = 18.00s exact


def midi_to_hz(midi_note: float) -> float:
    return 440.0 * (2.0 ** ((midi_note - 69.0) / 12.0))


def add_stereo(mix: np.ndarray, sig: np.ndarray, start_sec: float, pan: float = 0.0, gain: float = 1.0):
    """Add mono or stereo signal (shape (N,) or (N,2)) into mix at start_sec."""
    idx = int(round(start_sec * SR))
    if idx >= N_SAMPLES:
        return
    if sig.ndim == 1:
        # Equal-power pan: pan in [-1, 1]
        angle = (pan + 1.0) * (np.pi / 4.0)
        l_gain = np.cos(angle) * gain
        r_gain = np.sin(angle) * gain
        stereo = np.column_stack([sig * l_gain, sig * r_gain])
    else:
        stereo = sig * gain

    if idx < 0:
        stereo = stereo[-idx:]
        idx = 0
    end = min(N_SAMPLES, idx + len(stereo))
    length = end - idx
    if length > 0:
        mix[idx:end] += stereo[:length]


def synth_kick(length_sec: float = 0.36, punch: float = 1.0) -> np.ndarray:
    n = int(SR * length_sec)
    t = np.arange(n) / SR
    # Fast pitch drop: 170Hz -> 47Hz
    f_env = 46.5 + 135.0 * np.exp(-t * 36.0) + 45.0 * np.exp(-t * 140.0)
    phase = 2.0 * np.pi * np.cumsum(f_env) / SR
    body = np.sin(phase) * np.exp(-t * 8.2)
    # Crisp transient click
    rng = np.random.default_rng(42)
    click_noise = rng.standard_normal(n) * np.exp(-t * 260.0)
    sos = signal.butter(2, [900, 4800], btype="bandpass", fs=SR, output="sos")
    click = signal.sosfilt(sos, click_noise) * 0.45 * punch
    kick = np.tanh((body * 1.35 + click) * punch) * 0.92
    # Fade last 8ms cleanly
    fade = min(int(0.008 * SR), n)
    kick[-fade:] *= np.linspace(1.0, 0.0, fade)
    return kick


def synth_clap_snare(seed: int = 7) -> np.ndarray:
    length_sec = 0.24
    n = int(SR * length_sec)
    t = np.arange(n) / SR
    rng = np.random.default_rng(seed)
    noise_l = rng.standard_normal(n)
    noise_r = rng.standard_normal(n)

    # Multi-tap clap envelope (3 micro bursts at 0ms, 9ms, 18ms + tail)
    env = (
        0.55 * np.exp(-np.maximum(0, t) * 140.0)
        + 0.65 * (t >= 0.009) * np.exp(-np.maximum(0, t - 0.009) * 140.0)
        + 0.90 * (t >= 0.018) * np.exp(-np.maximum(0, t - 0.018) * 26.0)
    )
    sos = signal.butter(2, [1050, 5600], btype="bandpass", fs=SR, output="sos")
    clap_l = signal.sosfilt(sos, noise_l) * env
    clap_r = signal.sosfilt(sos, noise_r) * env

    # Snare body punch at 195Hz -> 135Hz
    f_body = 135.0 + 75.0 * np.exp(-t * 60.0)
    body = np.sin(2.0 * np.pi * np.cumsum(f_body) / SR) * np.exp(-t * 34.0) * 0.45
    out = np.column_stack([clap_l * 0.55 + body, clap_r * 0.55 + body])
    return np.tanh(out * 1.4) * 0.65


def synth_hat(open_hat: bool = False, seed: int = 19) -> np.ndarray:
    length_sec = 0.20 if open_hat else 0.055
    n = int(SR * length_sec)
    t = np.arange(n) / SR
    rng = np.random.default_rng(seed)
    # Metallic square-shimmer + filtered crisp white noise
    freqs = [3420, 4870, 6610, 8390, 10700]
    metal = sum(np.sign(np.sin(2 * np.pi * f * t)) for f in freqs) / len(freqs)
    raw = 0.30 * metal + 0.85 * rng.standard_normal(n)
    sos = signal.butter(3, 7400, btype="highpass", fs=SR, output="sos")
    bright = signal.sosfilt(sos, raw)
    decay = 16.0 if open_hat else 68.0
    env = (1.0 - np.exp(-t * 900.0)) * np.exp(-t * decay)
    return bright * env * (0.34 if open_hat else 0.24)


def synth_supersaw_chord(midi_notes: list[float], dur_sec: float, brightness: float = 4200.0) -> np.ndarray:
    n = int(SR * dur_sec)
    t = np.arange(n) / SR
    left = np.zeros(n)
    right = np.zeros(n)
    detunes = [-0.14, -0.06, 0.0, 0.06, 0.14]  # semitone fractions
    pans = [-0.75, -0.35, 0.0, 0.35, 0.75]
    rng = np.random.default_rng(101)
    for note in midi_notes:
        for d, p in zip(detunes, pans):
            freq = midi_to_hz(note + d)
            ph0 = rng.uniform(0, 1.0)
            # Band-friendly rich saw + warm triangle blend
            phs = (t * freq + ph0) % 1.0
            saw = 2.0 * phs - 1.0
            tri = 2.0 * np.abs(saw) - 1.0
            voice = 0.68 * saw + 0.32 * tri
            angle = (p + 1.0) * (np.pi / 4.0)
            left += voice * np.cos(angle)
            right += voice * np.sin(angle)

    scale = 1.0 / (len(midi_notes) * 2.2)
    left *= scale
    right *= scale

    sos = signal.butter(2, min(brightness, SR * 0.42), btype="lowpass", fs=SR, output="sos")
    left = signal.sosfilt(sos, left)
    right = signal.sosfilt(sos, right)

    att = min(int(0.018 * SR), n // 3)
    rel = min(int(0.060 * SR), n // 3)
    env = np.ones(n)
    if att > 0:
        env[:att] = np.linspace(0.0, 1.0, att)
    if rel > 0:
        env[-rel:] = np.linspace(1.0, 0.0, rel)
    return np.column_stack([left * env, right * env])


def synth_bass_note(midi_note: float, dur_sec: float, grit: float = 1.0) -> np.ndarray:
    n = int(SR * dur_sec)
    t = np.arange(n) / SR
    f = midi_to_hz(midi_note)
    # Mono sub sine + octave filtered saw punch
    sub = np.sin(2.0 * np.pi * f * t)
    phs = (t * f * 2.0) % 1.0
    saw = 2.0 * phs - 1.0
    sos = signal.butter(2, 420.0 * grit, btype="lowpass", fs=SR, output="sos")
    mid = signal.sosfilt(sos, saw) * np.exp(-t * 9.0) * 0.55
    env = (1.0 - np.exp(-t * 320.0)) * np.exp(-t * 2.6)
    rel = min(int(0.02 * SR), n // 3)
    if rel > 0:
        env[-rel:] *= np.linspace(1.0, 0.0, rel)
    sig = np.tanh((sub * 0.88 + mid) * 1.35) * env * 0.68
    return sig


def synth_pluck(midi_note: float, dur_sec: float = 0.28) -> np.ndarray:
    n = int(SR * dur_sec)
    t = np.arange(n) / SR
    f = midi_to_hz(midi_note)
    # FM glassy bell-pluck (modern tech commercial signature)
    mod_env = np.exp(-t * 28.0)
    mod = np.sin(2.0 * np.pi * (f * 2.0) * t) * 1.9 * mod_env
    carrier = np.sin(2.0 * np.pi * f * t + mod)
    shimmer = np.sin(2.0 * np.pi * (f * 3.003) * t) * 0.22 * np.exp(-t * 35.0)
    env = (1.0 - np.exp(-t * 600.0)) * np.exp(-t * 9.5)
    return (carrier + shimmer) * env * 0.36


def synth_impact(dur_sec: float = 0.75, intensity: float = 1.0) -> np.ndarray:
    n = int(SR * dur_sec)
    t = np.arange(n) / SR
    # Cinematic sub-boom + wide stereo transient air splash
    f_boom = 38.0 + 95.0 * np.exp(-t * 14.0)
    boom = np.sin(2.0 * np.pi * np.cumsum(f_boom) / SR) * np.exp(-t * 4.2) * 0.85
    rng = np.random.default_rng(int(intensity * 1000) + 3)
    nl = rng.standard_normal(n) * np.exp(-t * 11.0)
    nr = rng.standard_normal(n) * np.exp(-t * 11.0)
    sos = signal.butter(2, [600, 7500], btype="bandpass", fs=SR, output="sos")
    sl = signal.sosfilt(sos, nl) * 0.30
    sr_ = signal.sosfilt(sos, nr) * 0.30
    out = np.column_stack([boom + sl, boom + sr_]) * intensity
    return np.tanh(out * 1.25) * 0.78


def synth_riser(dur_sec: float, f_start: float = 220.0, f_end: float = 1760.0) -> np.ndarray:
    n = int(SR * dur_sec)
    t = np.arange(n) / SR
    prog = (t / dur_sec) ** 1.8
    freq = f_start * ((f_end / f_start) ** prog)
    phase = 2.0 * np.pi * np.cumsum(freq) / SR
    tone_l = np.sin(phase) * 0.25
    tone_r = np.sin(phase * 1.006 + 0.8) * 0.25

    rng = np.random.default_rng(55)
    # Time-chunked sweeping bandpass noise for smooth whoosh riser
    nl = rng.standard_normal(n)
    nr = rng.standard_normal(n)
    sos = signal.butter(2, [1200, 9000], btype="bandpass", fs=SR, output="sos")
    wl = signal.sosfilt(sos, nl) * (prog ** 1.5) * 0.28
    wr = signal.sosfilt(sos, nr) * (prog ** 1.5) * 0.28

    env = (prog ** 1.1)
    fade = min(int(0.012 * SR), n)
    env[-fade:] *= np.linspace(1.0, 0.0, fade)
    return np.column_stack([(tone_l + wl) * env, (tone_r + wr) * env]) * 0.62


def synth_whoosh(dur_sec: float = 0.22, pan_dir: int = 1) -> np.ndarray:
    n = int(SR * dur_sec)
    t = np.arange(n) / SR
    u = t / dur_sec
    env = np.sin(np.pi * u) ** 1.6
    rng = np.random.default_rng(88 + pan_dir)
    noise = rng.standard_normal(n)
    sos = signal.butter(2, [550, 4600], btype="bandpass", fs=SR, output="sos")
    w = signal.sosfilt(sos, noise) * env * 0.42
    pan = np.linspace(-0.75 * pan_dir, 0.75 * pan_dir, n)
    ang = (pan + 1.0) * (np.pi / 4.0)
    return np.column_stack([w * np.cos(ang), w * np.sin(ang)])


def synth_ui_chime(midi_notes: list[float], spacing: float = 0.045) -> np.ndarray:
    dur = spacing * len(midi_notes) + 0.45
    buf = np.zeros((int(SR * dur), 2))
    for i, m in enumerate(midi_notes):
        p = synth_pluck(m, dur_sec=0.40)
        idx = int(i * spacing * SR)
        end = min(len(buf), idx + len(p))
        pan = -0.25 + 0.25 * i
        ang = (pan + 1.0) * (np.pi / 4.0)
        buf[idx:end, 0] += p[: end - idx] * np.cos(ang)
        buf[idx:end, 1] += p[: end - idx] * np.sin(ang)
    return buf * 0.72


def build_track() -> np.ndarray:
    drums = np.zeros((N_SAMPLES, 2))
    music = np.zeros((N_SAMPLES, 2))
    sfx = np.zeros((N_SAMPLES, 2))

    kick_main = synth_kick(0.36, punch=1.05)
    kick_punch = synth_kick(0.30, punch=1.18)
    clap = synth_clap_snare()

    # Track kick timestamps for sidechain ducking on music bus!
    kick_times = []

    # --- INTRO HOOK (Beats 0..4 | 0.00s..1.80s): 3 Kinetic Slams + Riser ---
    for t_hit in [0.00, 0.60, 1.20]:
        add_stereo(drums, kick_punch, t_hit, gain=0.95)
        add_stereo(sfx, synth_impact(0.55, 0.85), t_hit, gain=0.72)
        kick_times.append(t_hit)

    # Intro tense pluck pulse on 16th grid
    intro_arp = [65, 68, 72, 75, 65, 68, 72, 77, 68, 72, 75, 79, 72, 75, 79, 84]
    for step, note in enumerate(intro_arp):
        t_s = step * (BEAT / 4.0)
        add_stereo(music, synth_pluck(note, 0.18), t_s, pan=((step % 2) * 0.5 - 0.25), gain=0.58)

    # Riser into Beat 4 Drop (1.15s -> 1.80s)
    add_stereo(sfx, synth_riser(0.65, 260, 2200), 1.15, gain=0.95)

    # --- MAIN GROOVE (Beats 4..34 | 1.80s..15.30s) ---
    # 4-on-the-floor Kicks, Claps on 2 & 4, Offbeat Open Hats, 16th Percussion!
    for b in range(4, 34):
        t_b = b * BEAT
        # Leave tiny 0.5-beat breath right before Scene transitions (b=17, b=25)? Keep kick driving, add fill!
        add_stereo(drums, kick_main, t_b, gain=0.96)
        kick_times.append(t_b)

        # Clap on backbeats (odd beats inside 4-beat bar: 5, 7, 9, 11...)
        if b % 2 == 1:
            add_stereo(drums, clap, t_b, gain=0.88)

        # Offbeat open hi-hat on b + 0.5
        add_stereo(drums, synth_hat(open_hat=True, seed=b + 10), t_b + 0.5 * BEAT, pan=0.18, gain=0.82)
        # Crisp closed 16th hats on 0.25 and 0.75
        add_stereo(drums, synth_hat(open_hat=False, seed=b + 50), t_b + 0.25 * BEAT, pan=-0.22, gain=0.65)
        add_stereo(drums, synth_hat(open_hat=False, seed=b + 90), t_b + 0.75 * BEAT, pan=0.22, gain=0.72)

    # Snare drum roll fills right before Scene 3 (Beat 17..18) and Scene 4 (Beat 25..26)
    for fill_beat in [17, 25]:
        for sub in range(4):
            t_f = (fill_beat + sub * 0.25) * BEAT
            add_stereo(drums, clap, t_f, gain=0.45 + 0.14 * sub)
        add_stereo(sfx, synth_riser(BEAT * 1.4, 320, 1900), (fill_beat - 0.4) * BEAT, gain=0.80)

    # --- CHORD PROGRESSION & DRIVING BASSLINE (Key: F Minor / Ab Major) ---
    # Progression in 2-beat blocks starting at Beat 4 (15 blocks = 30 beats: Beat 4..34)
    # Fm9 -> Dbmaj9 -> Abmaj7 -> Eb6 (uplifting, sleek tech-house / future-pop)
    prog_blocks = [
        (41, [65, 68, 72, 75, 79]),  # Fm9 (F2 bass)
        (37, [61, 65, 68, 72, 75]),  # Dbmaj7 (Db2 bass)
        (44, [63, 68, 72, 75, 80]),  # Abmaj7 (Ab2 bass)
        (39, [63, 67, 70, 75, 79]),  # Eb6 (Eb2 bass)
    ]

    arp_offsets = [0, 2, 4, 3, 1, 3, 4, 2]
    for blk_idx in range(15):
        b_start = 4 + blk_idx * 2
        t_blk = b_start * BEAT
        bass_midi, chord_midis = prog_blocks[blk_idx % 4]

        # Brightness opens up progressively across scenes!
        bright = 3600.0 if b_start < 18 else (4800.0 if b_start < 26 else 5800.0)
        chord_audio = synth_supersaw_chord(chord_midis, dur_sec=2.0 * BEAT, brightness=bright)
        add_stereo(music, chord_audio, t_blk, gain=0.62)

        # Syncopated Future-House Bassline (8th grid: 0.0, 0.5, 0.75, 1.0, 1.5)
        bass_pattern = [(0.0, 0.42, 0), (0.5, 0.22, 0), (0.75, 0.22, 12), (1.0, 0.42, 0), (1.5, 0.44, 0)]
        for off_b, dur_b, oct_shift in bass_pattern:
            if b_start + off_b < 34:
                b_sig = synth_bass_note(bass_midi + oct_shift, dur_b * BEAT, grit=1.15)
                add_stereo(music, b_sig, (b_start + off_b) * BEAT, pan=0.0, gain=0.88)

        # Sparkling melodic top arp (16th notes)
        for s in range(8):
            note_m = chord_midis[arp_offsets[s] % len(chord_midis)] + (12 if s in (2, 6) else 0)
            t_n = (b_start + s * 0.25) * BEAT
            if b_start + s * 0.25 < 34:
                pan_v = -0.45 if s % 2 == 0 else 0.45
                add_stereo(music, synth_pluck(note_m, 0.20), t_n, pan=pan_v, gain=0.46)

    # --- SCENE 5 STROBE HITS (Beats 34..36 | 15.30s..16.20s) + GRAND FINALE (16.20s..18.00s) ---
    # 3 dramatic 0.30s kinetic hits at 15.30s, 15.60s, 15.90s!
    strobe_chords = [
        (41, [65, 68, 72, 77]),  # Fm
        (43, [67, 70, 75, 79]),  # Eb/G
        (44, [68, 72, 75, 80]),  # Ab
    ]
    for idx_s, t_st in enumerate([15.30, 15.60, 15.90]):
        bm, cm = strobe_chords[idx_s]
        add_stereo(drums, kick_punch, t_st, gain=1.02)
        add_stereo(drums, clap, t_st, gain=0.75)
        add_stereo(sfx, synth_impact(0.35, 0.88), t_st, gain=0.72)
        add_stereo(music, synth_supersaw_chord(cm, 0.27, brightness=5800.0), t_st, gain=0.75)
        add_stereo(music, synth_bass_note(bm, 0.26, grit=1.2), t_st, gain=0.90)

    # Grand Finale Resolution on Beat 36 (16.20s -> 18.00s): Luminous Abmaj9 / Fmaj7sus2 halo!
    t_fin = 36 * BEAT  # 16.20s
    add_stereo(drums, kick_punch, t_fin, gain=1.05)
    add_stereo(sfx, synth_impact(1.30, 1.05), t_fin, gain=0.85)
    kick_times.append(t_fin)

    finale_chord = synth_supersaw_chord([65, 72, 75, 79, 84], dur_sec=1.75, brightness=5200.0)
    # Smooth lush tail fade on finale chord
    n_fc = len(finale_chord)
    tail_env = np.exp(-np.linspace(0, 2.4, n_fc))[:, None]
    add_stereo(music, finale_chord * tail_env, t_fin, gain=0.82)
    add_stereo(music, synth_bass_note(41, 1.55, grit=0.9), t_fin, gain=0.85)

    # --- EXACT VISUAL MOTION-SYNCED SFX ---
    # Scene Drops: 1.80s (Beat 4), 3.60s (Beat 8), 8.10s (Beat 18), 11.70s (Beat 26)
    for t_drop in [1.80, 3.60, 8.10, 11.70]:
        add_stereo(sfx, synth_impact(0.70, 0.95), t_drop, gain=0.78)
        add_stereo(sfx, synth_whoosh(0.24, pan_dir=1), t_drop - 0.10, gain=0.80)

    # Product Card Pops (Scene 2: Beats 8, 10, 12, 14)
    card_notes = [72, 75, 79, 84]
    for i, b_card in enumerate([8, 10, 12, 14]):
        add_stereo(sfx, synth_whoosh(0.16, pan_dir=(-1 if i % 2 else 1)), b_card * BEAT - 0.05, gain=0.55)
        add_stereo(sfx, synth_pluck(card_notes[i], 0.25), b_card * BEAT, pan=(-0.3 + 0.2 * i), gain=0.55)

    # Scene 3 Step Pops (Beats 18.5, 20.5, 22.5) + 100% Recharge Success Chime at Beat 24 (10.80s)
    for i, b_step in enumerate([18.5, 20.5, 22.5]):
        add_stereo(sfx, synth_pluck(75 + i * 2, 0.22), b_step * BEAT, gain=0.55)
    add_stereo(sfx, synth_ui_chime([72, 75, 79, 84, 91], spacing=0.042), 24.0 * BEAT, gain=0.92)

    # Scene 4 Agent Tier Pops (Beats 26.5, 28.0, 29.5)
    for i, b_tier in enumerate([26.5, 28.0, 29.5]):
        add_stereo(sfx, synth_ui_chime([70 + i * 2, 77 + i * 2], spacing=0.035), b_tier * BEAT, gain=0.65)

    # Finale URL Click & Shimmer at Beat 37 (16.65s)
    add_stereo(sfx, synth_ui_chime([79, 84, 87, 96], spacing=0.048), 37.0 * BEAT, gain=0.88)

    # --- SIDECHAIN PUMPING ON MUSIC BUS ---
    sc_env = np.ones(N_SAMPLES)
    duck_len = int(0.26 * SR)
    t_duck = np.arange(duck_len) / 0.26
    # Duck down to 0.34 at kick transient, smooth S-curve recovery
    duck_curve = 0.34 + 0.66 * (1.0 - np.cos(np.pi * np.minimum(1.0, t_duck / SR * 1.0))) * 0.5
    # Exact normalized curve over [0..1]
    u = np.linspace(0.0, 1.0, duck_len)
    duck_curve = 0.32 + 0.68 * (u ** 1.5)
    for kt in kick_times:
        if 1.80 <= kt < 15.30:
            idx = int(round(kt * SR))
            end = min(N_SAMPLES, idx + duck_len)
            sc_env[idx:end] = np.minimum(sc_env[idx:end], duck_curve[: end - idx])

    music *= sc_env[:, None]

    # --- MASTER BUS MIX, EQ & LIMITER ---
    master = drums * 0.96 + music * 0.88 + sfx * 0.80

    # Gentle high-pass at 28Hz to keep sub ultra-clean
    sos_hp = signal.butter(2, 28.0, btype="highpass", fs=SR, output="sos")
    master[:, 0] = signal.sosfilt(sos_hp, master[:, 0])
    master[:, 1] = signal.sosfilt(sos_hp, master[:, 1])

    # Clean fade-in (12ms) and smooth musical fade-out over final 0.38s (17.62s -> 18.00s)
    fi = int(0.012 * SR)
    fo = int(0.38 * SR)
    master[:fi] *= np.linspace(0.0, 1.0, fi)[:, None]
    master[-fo:] *= (np.linspace(1.0, 0.0, fo) ** 1.5)[:, None]

    # Warm mastering soft-clipper & -1.0 dBFS ceiling normalization
    peak = np.max(np.abs(master)) + 1e-9
    master = master / peak * 1.28
    master = np.tanh(master) / np.tanh(1.28) * 0.89
    return master


def main():
    out_dir = r"C:\Users\33054\.gemini\antigravity\brain\a5c41abe-6183-42af-85fe-61399461836d\scratch\promo_build"
    os.makedirs(out_dir, exist_ok=True)
    out_wav = os.path.join(out_dir, "bgm_master.wav")

    audio = build_track()
    pcm16 = np.clip(audio * 32767.0, -32768, 32767).astype(np.int16)

    with wave.open(out_wav, "wb") as wf:
        wf.setnchannels(2)
        wf.setsampwidth(2)
        wf.setframerate(SR)
        wf.writeframes(pcm16.tobytes())

    rms_db = 20.0 * np.log10(np.sqrt(np.mean(audio ** 2)) + 1e-9)
    peak_db = 20.0 * np.log10(np.max(np.abs(audio)) + 1e-9)
    print(f"Saved {out_wav} | duration={len(audio)/SR:.2f}s | RMS={rms_db:.2f} dBFS | Peak={peak_db:.2f} dBFS")


if __name__ == "__main__":
    main()
