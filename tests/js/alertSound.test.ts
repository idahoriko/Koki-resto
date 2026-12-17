import { describe, expect, it } from 'vitest';
import { AlertSound } from '../../resources/js/lib/alertSound';

// A stand-in for Chrome's AudioContext: it starts suspended, and resume() only works when the page was tapped
// (otherwise Chrome leaves the promise open).
class FakeContext {
    state: 'suspended' | 'running' | 'closed' = 'suspended';
    currentTime = 0;
    onstatechange: (() => void) | null = null;
    destination = {};
    started: number[] = [];
    constructor(private allowed: { now: boolean }) {}
    resume() {
        if (!this.allowed.now) return new Promise<void>(() => {});
        this.state = 'running';
        this.onstatechange?.();
        return Promise.resolve();
    }
    suspend() {
        this.state = 'suspended';
        this.onstatechange?.();
    }
    close() {
        this.state = 'closed';
        return Promise.resolve();
    }
    private node() {
        return { connect: (n: unknown) => n ?? this.node(), gain: param(), threshold: param(), knee: param(), ratio: param() };
    }
    createDynamicsCompressor() {
        return this.node();
    }
    createGain() {
        return this.node();
    }
    createOscillator() {
        return { ...this.node(), type: 'sine', frequency: param(), start: (at: number) => this.started.push(at), stop: () => {} };
    }
}
const param = () => ({ value: 0, setValueAtTime: () => {}, exponentialRampToValueAtTime: () => {} });

const make = (allowed: { now: boolean }) => {
    let ctx: FakeContext | null = null;
    const sound = new AlertSound(() => (ctx = new FakeContext(allowed)) as unknown as AudioContext);

    return { sound, ctx: () => ctx! };
};

describe('AlertSound', () => {
    it('plays nothing before the page was tapped, and does not wait on the browser', async () => {
        const { sound, ctx } = make({ now: false });
        expect(sound.wake()).toBe(false);
        expect(await sound.unlock()).toBe(false);
        expect(sound.ring()).toBe(false);
        expect(ctx().started).toEqual([]);
    });

    it('plays after a tap: three two-tone bursts for a ring, three sirens for an alarm', async () => {
        const allowed = { now: true };
        const { sound, ctx } = make(allowed);
        const seen: boolean[] = [];
        sound.onChange = (running) => seen.push(running);
        expect(await sound.unlock()).toBe(true);
        expect(seen).toEqual([true]);
        expect(sound.ring(660)).toBe(true);
        expect(ctx().started).toHaveLength(6);
        expect(sound.alarm()).toBe(true);
        expect(ctx().started).toHaveLength(9);
    });

    it('says when the browser stops the sound, and starts it again where allowed', async () => {
        const allowed = { now: true };
        const { sound, ctx } = make(allowed);
        const seen: boolean[] = [];
        sound.onChange = (running) => seen.push(running);
        await sound.unlock();
        ctx().suspend();
        expect(seen).toEqual([true, false]);
        expect(sound.ring()).toBe(false);
        expect(sound.wake()).toBe(true);
        expect(sound.ring()).toBe(true);
    });
});
