import assert from 'node:assert/strict';
import test from 'node:test';
import { calendarCabins, calendarPitches, sortCabins } from '../www/htdocs/assets/js/cabin-resources.mjs';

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
  { resource_id: 9, resource_name: 'Andere Kabine', start: new Date(2041, 0, 4, 11).toISOString(), end: new Date(2041, 0, 4, 12).toISOString() },
];
const names = values => values.map(value => value.name);

test('calendar includes standard cabins and only cabins occupied on the selected day', () => {
  assert.deepEqual(names(calendarCabins(cabins, events, [day])), ['Kabine 10', 'Kabine 2', 'Alte Kabine']);
  assert.deepEqual(names(calendarCabins(cabins, events, [nextDay])), ['Kabine 10', 'Kabine 2', 'Alte Kabine', 'Andere Kabine', 'Freie Kabine']);
  assert.deepEqual(names(calendarCabins(cabins, [], [day])), ['Kabine 10', 'Alte Kabine']);
  assert.deepEqual(names(calendarCabins([cabins[2], cabins[0], cabins[1], cabins[3]], events, [day])),
    ['Alte Kabine', 'Kabine 10', 'Kabine 2']);
});

test('weekly calendar combines occupied cabins across days without duplicates', () => {
  const duplicate = [...events, { ...events[0] }];
  assert.deepEqual(names(calendarCabins(cabins, duplicate, [day, nextDay])), ['Kabine 10', 'Kabine 2', 'Alte Kabine', 'Andere Kabine', 'Freie Kabine']);
});

test('cabin suggestions are alphabetically and naturally sorted without mutating resources', () => {
  assert.deepEqual(names(sortCabins(cabins.slice(0, 3))), ['Alte Kabine', 'Kabine 2', 'Kabine 10']);
  assert.equal(cabins[0].name, 'Kabine 10');
});

test('calendar keeps configured pitches and adds temporary pitches only when booked in the displayed period', () => {
  const resources = [
    { id: 1, type: 'pitch', name: 'Platz 2' },
    { id: 2, type: 'pitch', name: 'Platz 1' },
    { id: 3, type: 'cabin', name: 'Kabine' },
  ];
  const bookings = [
    { resource_id: 7, resource_name: 'Zusatzplatz', start: new Date(2041, 0, 3, 23).toISOString(), end: new Date(2041, 0, 4, 1).toISOString() },
    { resource_id: 8, resource_name: 'Anderer Platz', start: new Date(2041, 0, 4, 9).toISOString(), end: new Date(2041, 0, 4, 10).toISOString() },
  ];
  assert.deepEqual(names(calendarPitches(resources, bookings, [day])), ['Platz 2', 'Platz 1', 'Zusatzplatz']);
  assert.deepEqual(names(calendarPitches(resources, bookings, [nextDay])), ['Platz 2', 'Platz 1', 'Anderer Platz', 'Zusatzplatz']);
  assert.deepEqual(names(calendarPitches(resources, [], [day])), ['Platz 2', 'Platz 1']);
  assert.deepEqual(names(calendarPitches(resources, [...bookings, bookings[0]], [day, nextDay])),
    ['Platz 2', 'Platz 1', 'Anderer Platz', 'Zusatzplatz']);
});
