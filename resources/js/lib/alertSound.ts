// The loud sounds of the outlet screens (Web Audio), shared by the live screens (composables/useAlertSound) and the
// ticket printing of a printer device (lib/printerStation), which keeps one for as long as the page is open.
// Browsers only start sound after the page was tapped; until then nothing plays.

/** Two-tone bursts repeated three times, so a new order is heard across a noisy kitchen. */
const RING = [0, 0.55, 1.1];

export class AlertSound {
    private audio: AudioContext | null = null;
    private out: AudioNode | null = null;

    /** Called with true or false whenever the browser starts or stops the sound (another app, the tab hidden). */
    onChange: ((running: boolean) => void) | null = null;

    constructor(private readonly make: () => AudioContext = () => new AudioContext()) {}

    get running(): boolean {
        return this.audio?.state === 'running';
    }

    /**
     * Starts the sound, or starts it again after the browser stopped it. From a tap it always works; without one only
     * when the page was tapped before (Chrome's sticky user activation). Never waits on the browser: Chrome keeps the
     * promise of a refused start open until the next tap.
     */
    wake(): boolean {
        try {
            if (!this.audio) {
                this.audio = this.make();
                this.audio.onstatechange = () => this.onChange?.(this.running);
            }
            if (this.audio.state !== 'running') void this.audio.resume().catch(() => undefined);
        } catch {
            /* no Web Audio, or not allowed yet */
        }

        return this.running;
    }

    /** From a tap: starts the sound and says whether it plays. */
    async unlock(): Promise<boolean> {
        this.wake();
        if (this.audio && !this.running) {
            await Promise.race([this.audio.resume().catch(() => undefined), new Promise((r) => setTimeout(r, 500))]);
        }

        return this.running;
    }

    private output(): AudioNode | null {
        if (!this.audio) return null;
        if (!this.out) {
            // Square waves through a compressor with make-up gain sound much louder than soft sine beeps; the
            // device's own (media) volume still caps them.
            const comp = this.audio.createDynamicsCompressor();
            comp.threshold.value = -20;
            comp.knee.value = 6;
            comp.ratio.value = 8;
            const boost = this.audio.createGain();
            boost.gain.value = 1.8;
            comp.connect(boost).connect(this.audio.destination);
            this.out = comp;
        }

        return this.out;
    }

    private tone(freq: number, type: OscillatorType, at: number, length: number, volume = 1, slideTo?: number) {
        const dest = this.output();
        if (!this.audio || !dest) return;
        const osc = this.audio.createOscillator();
        const gain = this.audio.createGain();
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
    }

    /** A new order, dish or ticket: loud and repeated. Returns whether it could play. */
    ring(pitch = 880): boolean {
        if (!this.audio || !this.running) return false;
        const t = this.audio.currentTime;
        RING.forEach((d) => {
            this.tone(pitch, 'square', t + d, 0.2);
            this.tone(pitch * 1.5, 'square', t + d + 0.22, 0.25);
        });

        return true;
    }

    /** A low falling siren, unlike the new-order sound: something stopped working. Returns whether it could play. */
    alarm(): boolean {
        if (!this.audio || !this.running) return false;
        const t = this.audio.currentTime;
        [0, 0.5, 1].forEach((d) => this.tone(600, 'sawtooth', t + d, 0.42, 1, 280));

        return true;
    }

    close(): void {
        this.audio?.close().catch(() => {});
        this.audio = null;
        this.out = null;
    }
}
