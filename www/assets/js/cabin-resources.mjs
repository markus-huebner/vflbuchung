import { eventDaySegment } from './calendar-layout.mjs';

const cabinOrder = new Intl.Collator('de', { numeric: true, sensitivity: 'base' });

export function sortCabins(cabins) {
  return [...cabins].sort((a, b) => cabinOrder.compare(a.name, b.name) || Number(a.id) - Number(b.id));
}

export function calendarCabins(resources, events, days) {
  const visibleEvents = events.filter(event => days.some(day => eventDaySegment(event, day)));
  const bookedIds = new Set(visibleEvents.map(event => String(event.resource_id)));
  const cabins = resources.filter(resource =>
    resource.type === 'cabin' && (resource.is_standard_cabin !== false && resource.is_standard_cabin !== 0
      && resource.is_standard_cabin !== '0' || bookedIds.has(String(resource.id))));
  const ids = new Set(cabins.map(cabin => String(cabin.id)));
  for (const event of visibleEvents) {
    if (!ids.has(String(event.resource_id))) {
      cabins.push({ id: event.resource_id, name: event.resource_name, type: 'cabin' });
      ids.add(String(event.resource_id));
    }
  }
  return sortCabins(cabins);
}
