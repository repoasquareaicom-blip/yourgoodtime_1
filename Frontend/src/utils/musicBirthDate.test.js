import assert from 'node:assert/strict'
import test from 'node:test'
import { birthDateInput, checkBirthDate, displayBirthDate } from './musicBirthDate.js'

const today = '2026-12-24'

test('manual and registered birth dates round trip in day-first order', () => {
  const text = displayBirthDate('1975-02-07')
  assert.equal(text, '07/02/1975')
  assert.equal(birthDateInput(text), text)
  assert.equal(birthDateInput('07021975'), text)
  assert.equal(birthDateInput('07/021975'), text)
  assert.deepEqual(checkBirthDate(text, today), {
    iso: '1975-02-07', preview: 'Friday, 7th February 1975',
  })
})

test('rejects invalid or incomplete calendar dates and checks the inclusive upper bound', () => {
  for (const value of ['', '07/02/19', '7/2/1975', '1975-02-07', '31/04/1975', '29/02/1900', '00/12/2001', '12/31/1975']) {
    assert.ok(checkBirthDate(value, today).error, value)
  }
  assert.equal(checkBirthDate('29/02/2000', today).iso, '2000-02-29')
  assert.equal(checkBirthDate('24/12/2026', today).iso, today)
  assert.match(checkBirthDate('25/12/2026', today).error, /future/)
})
