/** One outlet shift's report (App\Shifts\ShiftReport), for the staff summary and back office. */
export type ShiftStats = { count: number; median: number | null; p90: number | null; max: number | null };
export type ShiftWarning = { key: string; label: string; count: number; items: string[] };
export type ShiftSalesGroup = { key: string; label: string; orders: number; portions: number; total: number };
export type ShiftReport = {
    id: number;
    outlet: string | null;
    open: boolean;
    opened_at: string;
    opened_by: string | null;
    closed_at: string | null;
    closed_by: string | null;
    hours: number;
    note: string | null;
    orders: { placed: number; confirmed: number; rejected: number; cancelled: number; waiting: number };
    sales: {
        total: number;
        portions: number;
        counters: (ShiftSalesGroup & { groups: ShiftSalesGroup[] })[];
    };
    cancelled: { qty: number; value: number; stages: { stage: string; label: string; qty: number; value: number }[] };
    times: { decide: ShiftStats; out: ShiftStats; served: ShiftStats };
    unfinished: ShiftWarning[];
    warnings: ShiftWarning[];
    printer: { tickets: number; reprints: number; cancels: number; unprinted: number; late: number; slowest_seconds: number | null } | null;
};

/** The open shift as staff screens show it (null: none open). */
export type ShiftStatus = { id: number; since: string; by: string | null } | null;

export const rupiah = (n: number) => 'Rp' + Math.round(n).toLocaleString('id-ID');
export const minutes = (n: number | null) => (n === null ? '–' : `${n.toLocaleString('id-ID')} mnt`);
