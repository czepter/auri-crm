import { describe, expect, it } from 'vitest'
import { ROLE_SUGGESTIONS, roleLabel } from './roles'

describe('roleLabel', () => {
    it('writes the known five through the catalogue', () => {
        expect(roleLabel('primary')).toBe('Hauptkontakt')
        expect(roleLabel('payer')).toBe('Zahlt')
    })

    it('leaves a freely written role as it was typed', () => {
        expect(roleLabel('Trauredner')).toBe('Trauredner')
        expect(roleLabel('Trauzeugin')).toBe('Trauzeugin')
    })

    it('suggests every known role but the reserved Hauptkontakt', () => {
        expect(ROLE_SUGGESTIONS).toEqual(['Partner', 'Zahlt', 'Planung', 'Dienstleister'])
    })
})
