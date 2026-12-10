import { onBeforeUnmount, ref } from 'vue';

/** Remembered per device, like the cashier choice: a kitchen tablet on a stand may not want to buzz. */
const VIBRATE_KEY = 'koki_getar';

/** Two-tone bursts repeated three times, so a new order is heard across a noisy kitchen. */
const RING = [0, 0.55, 1.1];
const NEW_ORDER_BUZZ = [400, 150, 400, 150, 400];
const STALE_BUZZ = [800, 300, 800];

/**
 * The loud new-order sound and the optional vibration shared by the service station, kitchen and bar screens and the
 * cashier's recap. Browsers only play sound after a tap, so nothing plays until enable() runs from a button.
 * Square waves through a compressor with make-up gain sound much louder than the old soft sine beeps; the device's
 * own volume still caps them.
 */
export function useAlertSound(pitch = 880) {
    const soundOn = ref(false);
    const canVibrate = typeof navigator !== 'undefined' && 'vibrate' in navigator;
    const vibrateOn = ref(canVibrate && localStorage.getItem(VIBRATE_KEY) !== '0');
    let audio: AudioContext | null = null;
    let out: AudioNode | null = null;

    const output = () => {
        if (!audio) return null;
        if (!out) {
            const comp = audio.createDynamicsCompressor();
            comp.threshold.value = -20;
            comp.knee.value = 6;
            comp.ratio.value = 8;
            const boost = audio.createGain();
            boost.gain.value = 1.8;
            comp.connect(boost).connect(audio.destination);
            out = comp;
        }
        return out;
    };

    const tone = (freq: number, type: OscillatorType, at: number, length: number, volume = 1, slideTo?: number) => {
        const dest = output();
        if (!audio || !dest) return;
        const osc = audio.createOscillator();
        const gain = audio.createGain();
        osc.type = type;
        osc.frequency.setValueAtTime(freq, at);
        if (slideTo) osc.frequency.exponentialRampToValueAtTime(slideTo, at + length);
        gain.gain.setValueAtTime(0.0001, at);
        gain.gain.exponentialRampToValueAtTime(volume, at + 0.01);
        gain.gain.setValueAtTime(volume, at + length - 0.04);
        gain.gain.exponentialRampToValueAtTime(0.0001, at + length);
        osc.connect(gain).connect(dest);
        osc.start(at);
        osc.stop(at + length + 0.02);
    };

    const buzz = (pattern: number[]) => {
        if (vibrateOn.value) navigator.vibrate?.(pattern);
    };

    /** A new order or dish: loud, repeated, and a buzz when vibration is on. */
    const ring = () => {
        buzz(NEW_ORDER_BUZZ);
        if (!audio || !soundOn.value) return;
        const t = audio.currentTime;
        RING.forEach((d) => {
            tone(pitch, 'square', t + d, 0.2);
            tone(pitch * 1.5, 'square', t + d + 0.22, 0.25);
        });
    };

    /** A low falling siren, unlike the new-order sound: the screen stopped refreshing. */
    const alarm = () => {
        if (!soundOn.value) return;
        buzz(STALE_BUZZ);
        if (!audio) return;
        const t = audio.currentTime;
        [0, 0.5, 1].forEach((d) => tone(600, 'sawtooth', t + d, 0.42, 1, 280));
    };

    const enable = async () => {
        audio = audio ?? new AudioContext();
        await audio.resume();
        soundOn.value = true;
        ring();
    };

    const toggleVibrate = () => {
        vibrateOn.value = !vibrateOn.value;
        localStorage.setItem(VIBRATE_KEY, vibrateOn.value ? '1' : '0');
        if (vibrateOn.value) navigator.vibrate?.(200);
    };

    onBeforeUnmount(() => audio?.close().catch(() => {}));

    return { soundOn, vibrateOn, canVibrate, enable, ring, alarm, toggleVibrate };
}
