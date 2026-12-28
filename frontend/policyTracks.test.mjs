import assert from 'node:assert/strict';
import { test } from 'node:test';
import { policyTracks } from './policyTracks.ts';

test('royalist effects and election thresholds follow player-count boundaries', () => {
  const tracks = [
    [5, ['No power', 'No power', 'Inspect policies', 'Execute', 'Execute + veto', 'Royalists win'], 3],
    [6, ['No power', 'No power', 'Inspect policies', 'Execute', 'Execute + veto', 'Royalists win'], 3],
    [7, ['No power', 'Investigate', 'Special election', 'Execute', 'Execute + veto', 'Royalists win'], 3],
    [8, ['No power', 'Investigate', 'Special election', 'Execute', 'Execute + veto', 'Royalists win'], 3],
    [9, ['Investigate', 'Investigate', 'Special election', 'Execute', 'Execute + veto', 'Royalists win'], 3],
    [10, ['Investigate', 'Investigate', 'Special election', 'Execute', 'Execute + veto', 'Royalists win'], 3],
    [11, ['Investigate', 'Investigate', 'Investigate', 'Special election', 'Execute', 'Execute + veto', 'Royalists win'], 4],
    [20, ['Investigate', 'Investigate', 'Investigate', 'Special election', 'Execute', 'Execute + veto', 'Royalists win'], 4],
  ];
  for (const [players, effects, threshold] of tracks) {
    const track = policyTracks(players);
    assert.deepEqual(track.royalist, effects, `${players} players`);
    assert.equal(track.kingElectionThreshold, threshold, `${players} players`);
  }
});

test('Parliamentarian beheadings follow the 9 and 15 player thresholds', () => {
  for (const [players, third, fourth] of [
    [8, 'No effect', 'No effect'],
    [9, 'King beheads', 'No effect'],
    [14, 'King beheads', 'No effect'],
    [15, 'King beheads', 'King beheads'],
    [20, 'King beheads', 'King beheads'],
  ]) {
    assert.deepEqual(policyTracks(players).parliamentarian, ['No effect', 'No effect', third, fourth, 'Parliament wins']);
  }
});

test('an incomplete lobby does not promise a player-dependent outcome', () => {
  const track = policyTracks(4);
  assert.equal(track.kingElectionThreshold, null);
  assert.ok(track.royalist.every(effect => effect === 'Depends on players'));
  assert.deepEqual(track.parliamentarian.slice(2, 4), ['Depends on players', 'Depends on players']);
});
