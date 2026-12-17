import { AlertSound } from '@/lib/alertSound';
import { onBeforeUnmount, ref } from 'vue';

/** Remembered per device, like the cashier choice: a kitchen tablet on a stand may not want to buzz. */
const VIBRATE_KEY = 'koki_getar';

const NEW_ORDER_BUZZ = [400, 150, 400, 150, 400];
const STALE_BUZZ = [800, 300, 800];

/**
 * The loud new-order sound and the optional vibration shared by the service station, kitchen and bar screens and the
 * cashier's recap. Browsers only play sound after a tap, so nothing plays until enable() runs from a button; when the
 * browser stops the sound later (another app took the speaker), soundOn turns false and the button shows again.
 */
export function useAlertSound(pitch = 880) {
    const soundOn = ref(false);
    const canVibrate = typeof navigator !== 'undefined' && 'vibrate' in navigator;
    const vibrateOn = ref(canVibrate && localStorage.getItem(VIBRATE_KEY) !== '0');
    const sound = new AlertSound();
    sound.onChange = (running) => (soundOn.value = running);
    // Turned on with a tap; a sound the browser stopped is started again at the next order where it allows that.
    let wanted = false;

    const buzz = (pattern: number[]) => {
        if (vibrateOn.value) navigator.vibrate?.(pattern);
    };

    /** A new order or dish: loud, repeated, and a buzz when vibration is on. */
    const ring = () => {
        buzz(NEW_ORDER_BUZZ);
        if (!wanted) return;
        sound.wake();
        sound.ring(pitch);
    };

    /** A low falling siren, unlike the new-order sound: the screen stopped refreshing. */
    const alarm = () => {
        if (!wanted) return;
        buzz(STALE_BUZZ);
        sound.wake();
        sound.alarm();
    };

    const enable = async () => {
        wanted = true;
        soundOn.value = await sound.unlock();
        ring();
    };

    const toggleVibrate = () => {
        vibrateOn.value = !vibrateOn.value;
        localStorage.setItem(VIBRATE_KEY, vibrateOn.value ? '1' : '0');
        if (vibrateOn.value) navigator.vibrate?.(200);
    };

    onBeforeUnmount(() => sound.close());

    return { soundOn, vibrateOn, canVibrate, enable, ring, alarm, toggleVibrate };
}
