// Runs the reference guard on cases read from stdin as JSON
// ([{policy, call, state, executed, agent}]) and prints what
// GuardEngineParityTest compares.
'use strict';
const E = require('./guard-engine.js');
let input = '';
process.stdin.on('data', d => { input += d; });
process.stdin.on('end', () => {
  const cases = JSON.parse(input);
  const out = cases.map(({ policy, call, state, executed, agent }) => {
    const res = E.evaluate(policy, call, state);
    return {
      result: res,
      kill: E.killStatus(policy, state || {}),
      anomaly: E.anomaly(policy, state || {}),
      log: E.logEntry(policy, call, res, executed, agent, state && state.now),
      errors: E.validatePolicy(policy),
    };
  });
  process.stdout.write(JSON.stringify(out));
});
