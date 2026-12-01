// The phone's location, read once when a guest sends an order to an outlet that checks it (any internet works;
// the outlet's Wi-Fi is not needed). Only sent with the order; the server keeps the distance, not the coordinates.

export type Reading = { lat: number; lng: number; accuracy: number };
export type PositionProblem = 'denied' | 'unavailable' | 'unsupported';

export function readPosition(timeoutMs = 12000): Promise<Reading> {
    return new Promise((resolve, reject) => {
        if (!('geolocation' in navigator)) return reject('unsupported' satisfies PositionProblem);
        navigator.geolocation.getCurrentPosition(
            (p) => resolve({ lat: p.coords.latitude, lng: p.coords.longitude, accuracy: Math.round(p.coords.accuracy) }),
            (e) => reject((e.code === e.PERMISSION_DENIED ? 'denied' : 'unavailable') satisfies PositionProblem),
            { enableHighAccuracy: true, timeout: timeoutMs, maximumAge: 30000 },
        );
    });
}

export function positionMessage(problem: unknown): string {
    switch (problem) {
        case 'denied':
            return 'Izin lokasi ditolak. Izinkan lokasi untuk halaman ini di pengaturan browser, lalu kirim lagi. Atau panggil pelayan.';
        case 'unsupported':
            return 'Browser ini tidak bisa membagikan lokasi. Silakan panggil pelayan untuk memesan.';
        default:
            return 'Lokasi HP belum terbaca. Pastikan lokasi (GPS) menyala, lalu kirim lagi.';
    }
}
