from odoo import api, models


class PosConfig(models.Model):
    _inherit = 'pos.config'

    @api.model
    def resto_bridge_status_url(self, config_id):
        """The KOKI Resto address the cashier reads its table statuses from (system parameter
        resto_bridge.status_url.<config id>, set by back office). Empty: no colours from the app."""
        return self.env['ir.config_parameter'].sudo().get_param(f'resto_bridge.status_url.{int(config_id)}') or ''
