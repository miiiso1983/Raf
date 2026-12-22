import { describe, expect, it } from 'vitest'
import { nearestGovernorate, parseCoordinates } from './place'
import { baghdadClock, repeatDate, shiftTimes } from './shift'

describe('parseCoordinates', () => {
  it('reads pasted coordinates and full Google Maps links', () => {
    const p = { lat: 33.3128, lng: 44.4211 }
    expect(parseCoordinates(' 33.3128, 44.4211 ')).toEqual(p)
    expect(parseCoordinates('33.3128 44.4211')).toEqual(p)
    expect(parseCoordinates('https://www.google.com/maps?q=33.3128,44.4211')).toEqual(p)
    expect(parseCoordinates('https://www.google.com/maps/search/?api=1&query=33.3128%2C44.4211')).toEqual(p)
    expect(parseCoordinates('https://www.google.com/maps/@33.3128,44.4211,17z')).toEqual(p)
  })
  it('prefers the place over the map centre', () => {
    expect(parseCoordinates('https://www.google.com/maps/place/X/@33.1,44.1,17z/data=!3m1!4b1!3d33.3128!4d44.4211')).toEqual({ lat: 33.3128, lng: 44.4211 })
  })
  it('rejects text, short links and points outside Iraq', () => {
    for (const s of ['', 'الكرادة', 'https://maps.app.goo.gl/AbC123', '51.5, -0.12', '44.4211, 33.3128', '100%']) expect(parseCoordinates(s)).toBeNull()
  })
})

it('guesses the governorate from the nearest capital', () => {
  const govs = [{ code: 'BGD', capital: { lat: 33.3152, lng: 44.3661 } }, { code: 'BSR', capital: { lat: 30.5085, lng: 47.7804 } }, { code: 'X', capital: null }]
  expect(nearestGovernorate({ lat: 30.52, lng: 47.8 }, govs)).toBe('BSR')
  expect(nearestGovernorate({ lat: 30.52, lng: 47.8 }, [])).toBeNull()
})

describe('shift times', () => {
  it('shows UTC instants on the Baghdad clock', () => {
    expect(baghdadClock('2027-01-03T22:30:00+00:00')).toEqual({ date: '2027-01-04', time: '01:30' })
  })
  it('ends a night shift on the next day', () => {
    expect(shiftTimes('2027-01-31', '09:00', '13:00')).toEqual({ starts_at: '2027-01-31T09:00:00+03:00', ends_at: '2027-01-31T13:00:00+03:00' })
    expect(shiftTimes('2027-01-31', '22:00', '02:00').ends_at).toBe('2027-02-01T02:00:00+03:00')
  })
  it('repeats an old task tomorrow and a future one on the day after it', () => {
    const now = Date.parse('2027-01-03T22:30:00Z')   // already 4 January in Baghdad
    expect(repeatDate('2026-12-01T06:00:00Z', now)).toBe('2027-01-05')
    expect(repeatDate('2027-01-09T06:00:00Z', now)).toBe('2027-01-10')
  })
})
