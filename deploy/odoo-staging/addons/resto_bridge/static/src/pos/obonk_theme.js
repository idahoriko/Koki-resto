import { PosStore } from "@point_of_sale/app/services/pos_store";
import { patch } from "@web/core/utils/patch";

// Obonk look only on the Obonk cashiers (company "POS OBONK ..."); other brands keep Odoo's own.
patch(PosStore.prototype, {
    async afterProcessServerData() {
        const result = await super.afterProcessServerData(...arguments);
        const obonk = /^POS OBONK/i.test(this.company?.name || "");
        document.body.classList.toggle("koki-obonk", obonk);
        // Tables as a grid by number (kanban) unless this tablet already chose with the # button.
        if (obonk && !localStorage.getItem("floorPlanStyle")) {
            localStorage.setItem("floorPlanStyle", "kanban");
        }
        if (obonk && !document.getElementById("koki-obonk-font")) {
            const link = Object.assign(document.createElement("link"), {
                id: "koki-obonk-font",
                rel: "stylesheet",
                href: "https://fonts.bunny.net/css?family=league-spartan:400,500,600,700&display=swap",
            });
            document.head.appendChild(link);
        }
        return result;
    },
});
