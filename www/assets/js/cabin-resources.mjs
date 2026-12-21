import { eventDaySegment } from './calendar-layout.mjs';

const cabinOrder = new Intl.Collator('de', { numeric: true, sensitivity: 'base' });

export function sortCabins(cabins) {
  return [...cabins].sort((a, b) => cabinOrder.compare(a.name, b.name) || Number(a.id) - Number(b.id));
}

function withBookedExtras(configured, events, type) {
  const ids = new Set(configured.map(resource => String(resource.id)));
  const additional = [];
  for (const event of events) {
    if (!ids.has(String(event.resource_id))) {
      additional.push({ id: event.resource_id, name: event.resource_name, type });
      ids.add(String(event.resource_id));
    }
  }
  return [...configured, ...sortCabins(additional)];
}

export function calendarCabins(resources, events, days) {
  const visibleEvents = events.filter(event => days.some(day => eventDaySegment(event, day)));
  const bookedIds = new Set(visibleEvents.map(event => String(event.resource_id)));
  const cabins = resources.filter(resource =>
    resource.type === 'cabin' && (resource.is_standard_cabin !== false && resource.is_standard_cabin !== 0
      && resource.is_standard_cabin !== '0' || bookedIds.has(String(resource.id))));
  return withBookedExtras(cabins, visibleEvents, 'cabin');
}

export function calendarPitches(resources, events, days) {
  const pitches = resources.filter(resource => resource.type === 'pitch');
  const visibleEvents = events.filter(event => days.some(day => eventDaySegment(event, day)));
  return withBookedExtras(pitches, visibleEvents, 'pitch');
}
