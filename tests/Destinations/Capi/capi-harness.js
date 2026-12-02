// Runs the browser tool's engine on each input: node capi-harness.js input.json
// {now, cases: [payload text]} answers the checker's findings; {values: [[value, calling code]]}
// answers each value's email clean-up, Google's, and its phone number.
'use strict';
const fs = require('fs');
const path = require('path');
const E = require(path.join(__dirname, 'capi-engine.js'));
const input = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const out = input.cases
  ? input.cases.map(text => E.check(text, input.now))
  : input.values.map(([v, cc]) => [E.N.email(v, false), E.N.email(v, true), E.N.phone(v, cc), E.sha256(v)]);
process.stdout.write(JSON.stringify(out));
