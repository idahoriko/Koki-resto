import { PosStore } from "@point_of_sale/app/services/pos_store";
import { patch } from "@web/core/utils/patch";

// Obonk look only on the Obonk cashiers; other brands keep Odoo's own. An Obonk cashier sells from its outlet company
// ("OBONK SOLO", since 9 Dec 2026 and on production) or from a POS company of the Odoo 12 pattern ("POS OBONK ...").
patch(PosStore.prototype, {
    async afterProcessServerData() {
        const result = await super.afterProcessServerData(...arguments);
        const obonk = /^(POS )?OBONK\b/i.test(this.company?.name || "");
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
