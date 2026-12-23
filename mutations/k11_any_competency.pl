# Remove the conditions on every competency, deleted or not.
s/!in_array\(\(int\)\$leaf->competencyid, \$competencyids, true\)/false/;
