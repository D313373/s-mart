import re
import sqlite3
import unittest
from pathlib import Path


class PublicCatalogFilterTests(unittest.TestCase):
    def test_approved_stock_only(self):
        source = (Path(__file__).resolve().parents[2] / "host-api/public_html/v1.php").read_text()
        query = re.search(r'\$pdo->query\("(SELECT id,sku,title,category,condition_normalized,status,price_minor,list_price,qty_on_hand,currency,source_payload FROM inventory_units WHERE .*? ORDER BY id)"\)', source)
        self.assertIsNotNone(query, "catalog SQL not found")
        db = sqlite3.connect(":memory:")
        db.execute("CREATE TABLE inventory_units (id INTEGER,sku TEXT,title TEXT,category TEXT,condition_normalized TEXT,status TEXT,price_minor INTEGER,list_price REAL,qty_on_hand INTEGER,currency TEXT,source_payload TEXT)")
        for index, (status, sku, qty) in enumerate(
                [("review", "s", 1), ("held", "s", 1), ("sold:NOT_STARTED", "s", 1),
                 ("active", "s", 1), ("ready_to_list", "s", 1), ("live", "s", 1),
                 ("live", "", 1), ("active", "s", 0)], start=1):
            db.execute("INSERT INTO inventory_units (id,sku,title,status,qty_on_hand) VALUES (?,?,?,?,?)",
                       (index, sku, "Item", status, qty))
        rows = db.execute(query.group(1)).fetchall()
        self.assertEqual([row[0] for row in rows], [4, 5, 6])


if __name__ == "__main__":
    unittest.main()
