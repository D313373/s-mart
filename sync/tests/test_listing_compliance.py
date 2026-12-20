import unittest

from ebay.envelope_core import patch_body_for_field
from ebay.listing_compliance import RESALE_DISCLAIMER_HTML, ensure_resale_disclaimer
from ebay.sync import _description


class LegacyListingComplianceTest(unittest.TestCase):
    def test_title_patch_preserves_identifiers_and_rejects_unsafe_edits(self):
        patch = patch_body_for_field('title', 'Pacific Office Automation POA-CE410X Black Toner')
        self.assertEqual(patch['title'], 'POA-CE410X Black Toner')
        self.assertEqual(patch['ebay_inventory_item']['product']['title'], patch['title'])
        self.assertEqual(patch_body_for_field('title', 'X' * 80)['title'], 'X' * 80)
        for title in ('Pacific Office Automation', 'Pacific Office Toner',
                      'Toner for Pacific Office CE410X', 'X' * 75 + ' POA-CE410X'):
            with self.subTest(title=title):
                self.assertIsNone(patch_body_for_field('title', title))

    def test_legacy_titles_and_trading_revision(self):
        from unittest.mock import patch
        from xml.etree import ElementTree
        from ebay import trading
        from ebay.sync import _title
        from ebay.listing_compliance_sync import active_targets

        original = 'Pacific Office Automation POA-CE410X Black Toner'
        expected = 'POA-CE410X Black Toner'
        overlong = 'X' * 75 + ' POA-CE410X'
        self.assertEqual(_title({'item_type': 'component', 'component_spec': original}), expected)
        with self.assertRaisesRegex(ValueError, 'staff review'):
            _title({'item_type': 'component', 'component_spec': overlong})
        targets = active_targets([{'ebay_item_id': '123', 'status': 'live', 'qty_on_hand': 1, 'title': overlong}])
        self.assertEqual(targets[0]['title'], overlong)
        with patch.object(trading, 'trading_call', return_value=(200, None, '')) as call, \
                patch.object(trading, 'trading_ack_ok', return_value=True):
            with self.assertRaisesRegex(ValueError, 'staff review'):
                trading.revise_item_details('123', title=overlong, token='test')
            call.assert_not_called()
            description = '<p>Toner &amp; accessories</p>'
            trading.revise_item_details('123', title=original, description=description, token='test')
            call.assert_called_once()
            item = ElementTree.fromstring(call.call_args.args[1])
            self.assertEqual(item.findtext('Title'), expected)
            self.assertEqual(item.findtext('Description'), ensure_resale_disclaimer(description))

    def test_existing_and_generated_descriptions(self):
        original = '<p><em>Original description</em> &amp; accessories.</p>'
        for row in ({'description_html': original}, {'listingDescription': original},
                    {'item_type': 'ram', 'brand': 'Samsung', 'component_spec': '8GB DDR4'}):
            with self.subTest(fields=list(row)):
                result = _description(row, 2, 'test')
                self.assertEqual(result.count(RESALE_DISCLAIMER_HTML), 1)
                if 'item_type' not in row:
                    self.assertTrue(result.startswith(original))
                self.assertEqual(_description({'description_html': result}, 2, 'retry'), result)

    def test_manual_edit_and_retry(self):
        text = '<p>Independent resale. Not affiliated with any seller.</p>'
        expected = ensure_resale_disclaimer(text)
        self.assertTrue(expected.startswith(text))
        self.assertEqual(expected.count(RESALE_DISCLAIMER_HTML), 1)
        for value in (text, expected):
            patch = patch_body_for_field('description', value)
            self.assertEqual(patch['description_html'], expected)
            self.assertEqual(patch['ebay_inventory_item']['product']['description'], expected)
            self.assertEqual(patch['ebay_offer']['listingDescription'], expected)
