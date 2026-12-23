# Count a rating whose competency no longer exists.
s/^               JOIN \{" \. .*? c ON c\.id = r\.competencyid\n//m;
