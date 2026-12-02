import assert from 'node:assert/strict';
import test from 'node:test';
import { calendarCabins, sortCabins } from '../www/assets/js/cabin-resources.mjs';

const cabins = [
  { id: 1, name: 'Kabine 10', type: 'cabin', is_standard_cabin: true },
  { id: 2, name: 'Kabine 2', type: 'cabin', is_standard_cabin: false },
  { id: 3, name: 'Alte Kabine', type: 'cabin', is_standard_cabin: true },
  { id: 4, name: 'Unbelegt', type: 'cabin', is_standard_cabin: false },
  { id: 5, name: 'Platz', type: 'pitch' },
];
const day = new Date(2041, 0, 3, 12);
const nextDay = new Date(2041, 0, 4, 12);
const events = [
  { resource_id: 2, resource_name: 'Kabine 2', start: new Date(2041, 0, 3, 23).toISOString(), end: new Date(2041, 0, 4, 1).toISOString() },
  { resource_id: 7, resource_name: 'Freie Kabine', start: new Date(2041, 0, 4, 9).toISOString(), end: new Date(2041, 0, 4, 10).toISOString() },
  { resource_id: 8, resource_name: 'Außerhalb', start: new Date(2041, 0, 5, 0).toISOString(), end: new Date(2041, 0, 5, 1).toISOString() },
];
const names = values => values.map(value => value.name);

test('calendar includes standard cabins and only cabins occupied on the selected day', () => {
  assert.deepEqual(names(calendarCabins(cabins, events, [day])), ['Alte Kabine', 'Kabine 2', 'Kabine 10']);
  assert.deepEqual(names(calendarCabins(cabins, events, [nextDay])), ['Alte Kabine', 'Freie Kabine', 'Kabine 2', 'Kabine 10']);
  assert.deepEqual(names(calendarCabins(cabins, [], [day])), ['Alte Kabine', 'Kabine 10']);
});

test('weekly calendar combines occupied cabins across days without duplicates', () => {
  const duplicate = [...events, { ...events[0] }];
  assert.deepEqual(names(calendarCabins(cabins, duplicate, [day, nextDay])), ['Alte Kabine', 'Freie Kabine', 'Kabine 2', 'Kabine 10']);
});

test('cabin suggestions are alphabetically and naturally sorted without mutating resources', () => {
  assert.deepEqual(names(sortCabins(cabins.slice(0, 3))), ['Alte Kabine', 'Kabine 2', 'Kabine 10']);
  assert.equal(cabins[0].name, 'Kabine 10');
});
