import { PosStore } from "@point_of_sale/app/services/pos_store";
import { patch } from "@web/core/utils/patch";

// Colours the floor plan from the QR orders in KOKI Resto: masuk (waiting for a waiter), konfirmasi (nothing out of
// the kitchen yet), masak (some dishes out), tagihan (all out and on the bill). The app answers table ids and
// statuses only; a table with nothing going on keeps Odoo's own look.
const LABELS = { masuk: "Pesanan masuk", konfirmasi: "Dikonfirmasi", masak: "Dimasak", tagihan: "Di tagihan" };
const EVERY_MS = 5000;

patch(PosStore.prototype, {
    async afterProcessServerData() {
        const result = await super.afterProcessServerData(...arguments);
        try {
            const url = await this.data.call("pos.config", "resto_bridge_status_url", [this.config.id]);
            if (url) {
                this.kokiTableStatus = {};
                this.kokiStartTableStatus(url);
            }
        } catch {
            // Without the address the floor plan stays Odoo's own.
        }
        return result;
    },

    kokiStartTableStatus(url) {
        const load = async () => {
            try {
                const response = await fetch(url, { cache: "no-store", credentials: "omit" });
                if (response.ok) {
                    this.kokiTableStatus = (await response.json()).tables || {};
                    document.body.classList.remove("koki-status-offline");
                } else {
                    document.body.classList.add("koki-status-offline");
                }
            } catch {
                document.body.classList.add("koki-status-offline");
            }
            this.kokiPaintTables();
        };
        load();
        setInterval(load, EVERY_MS);
        // Odoo redraws the floor plan when tables change: paint again after each redraw.
        new MutationObserver(() => this.kokiPaintTables()).observe(document.body, { childList: true, subtree: true });
        this.kokiAddLegend();
    },

    kokiPaintTables() {
        for (const element of document.querySelectorAll(".floor-table[data-table_id]")) {
            const id = element.dataset.table_id;
            let status = this.kokiTableStatus?.[id]?.status;
            // Paid in Odoo: the app does not know, but the table no longer has an open order.
            if (status === "tagihan" && !this.models["restaurant.table"]?.get(Number(id))?.getOrder?.()) {
                status = undefined;
            }
            if ((element.dataset.kokiStatus || undefined) !== status) {
                if (status) {
                    element.dataset.kokiStatus = status;
                    element.dataset.kokiLabel = LABELS[status];
                } else {
                    delete element.dataset.kokiStatus;
                    delete element.dataset.kokiLabel;
                }
            }
        }
    },

    kokiAddLegend() {
        if (document.getElementById("koki-status-legend")) {
            return;
        }
        const legend = document.createElement("div");
        legend.id = "koki-status-legend";
        for (const [status, label] of Object.entries(LABELS)) {
            const item = document.createElement("span");
            item.dataset.kokiStatus = status;
            item.textContent = label;
            legend.appendChild(item);
        }
        const offline = document.createElement("span");
        offline.className = "koki-offline";
        offline.textContent = "Status QR tidak tersambung";
        legend.appendChild(offline);
        document.body.appendChild(legend);
    },
});
