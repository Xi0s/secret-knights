export function policyTracks(players: number) {
  if (players < 5) {
    return {
      royalist: Array<string>(6).fill('Depends on players'),
      parliamentarian: ['No effect', 'No effect', 'Depends on players', 'Depends on players', 'Parliament wins'],
      kingElectionThreshold: null,
    };
  }

  const royalist = [
    players >= 9 ? 'Investigate' : 'No power',
    players >= 7 ? 'Investigate' : 'No power',
    players <= 6 ? 'Inspect policies' : 'Special election',
    'Execute',
    'Execute + veto',
    'Royalists win',
  ];
  if (players > 10) royalist.unshift('Investigate');

  return {
    royalist,
    parliamentarian: [
      'No effect',
      'No effect',
      players >= 9 ? 'King beheads' : 'No effect',
      players > 14 ? 'King beheads' : 'No effect',
      'Parliament wins',
    ],
    kingElectionThreshold: players > 10 ? 4 : 3,
  };
}
