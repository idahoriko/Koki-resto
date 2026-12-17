// Small receipt printers over Bluetooth Low Energy (Web Bluetooth, Chrome on Android), with ESC/POS bytes.
// Chrome reaches BLE only: a printer that speaks classic Bluetooth alone never shows in the chooser.

// Write services of common 58/80 mm receipt printers. Web Bluetooth only exposes the services listed here.
export const PRINTER_SERVICES = [
    '000018f0-0000-1000-8000-00805f9b34fb',
    '0000ff00-0000-1000-8000-00805f9b34fb',
    '0000ffe0-0000-1000-8000-00805f9b34fb',
    '0000fff0-0000-1000-8000-00805f9b34fb',
    '0000ae30-0000-1000-8000-00805f9b34fb',
    '0000ae00-0000-1000-8000-00805f9b34fb',
    '0000fee7-0000-1000-8000-00805f9b34fb',
    '0000ff12-0000-1000-8000-00805f9b34fb',
    'e7810a71-73ae-499d-8c15-faa9aef0c3f2',
    '49535343-fe7d-4ae5-8fa9-9fafd205e455',
];

type Characteristic = {
    uuid: string;
    properties: { write: boolean; writeWithoutResponse: boolean };
    writeValueWithResponse?: (data: BufferSource) => Promise<void>;
    writeValueWithoutResponse?: (data: BufferSource) => Promise<void>;
    writeValue: (data: BufferSource) => Promise<void>;
};
type Service = { uuid: string; getCharacteristics: () => Promise<Characteristic[]> };
type Server = { connected: boolean; connect: () => Promise<Server>; disconnect: () => void; getPrimaryServices: () => Promise<Service[]> };
export type BleDevice = EventTarget & {
    id: string;
    name?: string;
    gatt?: Server;
    watchAdvertisements?: () => Promise<void>;
    watchingAdvertisements?: boolean;
};
type Bluetooth = {
    requestDevice: (o: unknown) => Promise<BleDevice>;
    /** Printers this site was allowed before (Chrome with the newer Bluetooth permissions): no chooser needed. */
    getDevices?: () => Promise<BleDevice[]>;
};

export function bluetooth(): Bluetooth | null {
    return (navigator as unknown as { bluetooth?: Bluetooth }).bluetooth ?? null;
}

export class BlePrinter {
    private channel: Characteristic | null = null;
    path = '';
    /** When bytes last went to the printer (ms), to keep an idle link awake. */
    lastWrite = 0;

    constructor(readonly device: BleDevice) {}

    get name(): string {
        return this.device.name || 'Printer tanpa nama';
    }

    get connected(): boolean {
        return !!this.device.gatt?.connected && !!this.channel;
    }

    /** Opens the chooser: the person picks the printer (a browser rule: it needs a tap). */
    static async choose(): Promise<BlePrinter> {
        const bt = bluetooth();
        if (!bt) throw new Error('Browser ini tidak bisa memakai Bluetooth. Pakai Chrome di Android.');
        const device = await bt.requestDevice({ acceptAllDevices: true, optionalServices: PRINTER_SERVICES });
        const printer = new BlePrinter(device);
        await printer.connect();

        return printer;
    }

    /** Connects (again) to the chosen printer and finds a characteristic to write to. No chooser needed. */
    async connect(): Promise<void> {
        const gatt = this.device.gatt;
        if (!gatt) throw new Error('Printer ini tidak punya sambungan BLE.');
        const server = await gatt.connect();
        const services = await server.getPrimaryServices().catch(() => [] as Service[]);
        for (const service of services) {
            const chars = await service.getCharacteristics().catch(() => [] as Characteristic[]);
            const writable = chars.find((c) => c.properties.write || c.properties.writeWithoutResponse);
            if (writable) {
                this.channel = writable;
                this.path = `${short(service.uuid)} / ${short(writable.uuid)}`;
                this.lastWrite = Date.now();

                return;
            }
        }
        server.disconnect();
        throw new Error(
            services.length
                ? `Tersambung, tapi jalur cetaknya tidak dikenal (layanan: ${services.map((s) => short(s.uuid)).join(', ')}).`
                : 'Tersambung, tapi printer tidak punya jalur cetak yang dikenal.',
        );
    }

    disconnect(): void {
        this.device.gatt?.disconnect();
        this.channel = null;
    }

    /**
     * Keeps an idle link awake: many small printers drop the Bluetooth link, or sleep, after a minute or two without
     * data. DLE EOT 1 asks for the printer's status: it prints nothing and does not reset the print mode.
     */
    async ping(): Promise<void> {
        await this.print(new Uint8Array([0x10, 0x04, 0x01]));
    }

    /** Sends the bytes in small pieces: many printers only take about 20 bytes per write. */
    async print(bytes: Uint8Array): Promise<void> {
        if (!this.connected) await this.connect();
        this.lastWrite = Date.now();
        const ch = this.channel!;
        const withResponse = ch.properties.write;
        const size = withResponse ? 180 : 20;
        for (let i = 0; i < bytes.length; i += size) {
            const part = bytes.slice(i, i + size);
            if (withResponse) await (ch.writeValueWithResponse ?? ch.writeValue).call(ch, part);
            else {
                await (ch.writeValueWithoutResponse ?? ch.writeValue).call(ch, part);
                await new Promise((r) => setTimeout(r, 15));
            }
        }
    }
}

function short(uuid: string): string {
    const m = uuid.match(/^0000([0-9a-f]{4})-0000-1000-8000-00805f9b34fb$/i);

    return m ? m[1] : uuid.slice(0, 8);
}

/** ESC/POS ticket builder for 58 mm paper (32 characters a line). Non-ASCII letters are printed plainly. */
export class Ticket {
    private out: number[] = [0x1b, 0x40];

    /** Characters a line on 58 mm paper (font A); 80 mm paper takes 48. */
    static readonly WIDTH = 32;

    /** `width`: characters a line in the normal font, 32 on 58 mm paper and 48 on 80 mm. */
    constructor(readonly width: number = Ticket.WIDTH) {}

    text(s: string): this {
        const plain = s
            .normalize('NFD')
            .replace(/[̀-ͯ]/g, '')
            .replace(/[^\x20-\x7e\n]/g, '?');
        for (const ch of plain) this.out.push(ch.charCodeAt(0));

        return this;
    }

    line(s = ''): this {
        return this.text(s + '\n');
    }

    /** Double height only: still the full width of characters a line, easy to read from a step away. */
    tall(on: boolean): this {
        this.out.push(0x1b, 0x21, on ? 0x10 : 0x00);

        return this;
    }

    big(on: boolean): this {
        this.out.push(0x1b, 0x21, on ? 0x30 : 0x00);

        return this;
    }

    bold(on: boolean): this {
        this.out.push(0x1b, 0x45, on ? 1 : 0);

        return this;
    }

    center(on: boolean): this {
        this.out.push(0x1b, 0x61, on ? 1 : 0);

        return this;
    }

    rule(): this {
        return this.line('-'.repeat(this.width));
    }

    /** Feed and partial cut (GS V 66): printers with a cutter cut the paper, the others ignore it. */
    cut(): this {
        this.out.push(0x1d, 0x56, 0x42, 0x00);

        return this;
    }

    feed(lines = 4): this {
        this.out.push(0x1b, 0x64, lines);

        return this;
    }

    /** Commands as they are, e.g. the printer's buzzer (kitchenTicket.buzzerBytes). */
    raw(bytes: number[]): this {
        this.out.push(...bytes);

        return this;
    }

    bytes(): Uint8Array {
        return new Uint8Array(this.out);
    }
}
