"""Check actual right edges in the rendered two-line invoice, not source CSS."""
import sys
import xml.etree.ElementTree as ET

root = ET.parse(sys.argv[1]).getroot()
words = [(w.text or "", float(w.attrib["xMax"])) for w in root.iter()
         if w.tag.rsplit("}", 1)[-1] == "word"]
# Unit and line prices occur more than once; the rightmost is the Total column.
amounts = ["12.00", "1.00", "13.00", "1.05", "14.05"]
edges = {}
for amount in amounts:
    matches = [x for text, x in words if text == amount]
    assert matches, f"Missing fixture amount {amount}"
    edges[amount] = max(matches)
assert max(edges.values()) - min(edges.values()) < 1.0, edges
print("Invoice monetary column right edges (points):", edges)
