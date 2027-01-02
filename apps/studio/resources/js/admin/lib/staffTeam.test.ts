import { describe, expect, it } from 'vitest'
import { memberActions, requiresPasswordForRoleChange, teamHeadlineState } from './staffTeam'

describe('staffTeam (Board 15)', () => {
  it('prioritises expiring invitations, then pending invitations, then member count', () => {
    expect(teamHeadlineState({ expiringCount: 1, pendingCount: 2, memberCount: 3 })).toEqual({ kind: 'expiring', count: 1 })
    expect(teamHeadlineState({ expiringCount: 0, pendingCount: 2, memberCount: 3 })).toEqual({ kind: 'pending', count: 2 })
    expect(teamHeadlineState({ expiringCount: 0, pendingCount: 0, memberCount: 3 })).toEqual({ kind: 'members', count: 3 })
  })

  it('returns only supported backend actions and never offers self-edits or member deletion', () => {
    expect(memberActions({ isSelf: true, canChangeRole: false, transferable: false })).toEqual([])
    expect(memberActions({ isSelf: true, canChangeRole: true, transferable: true })).toEqual([])
    expect(memberActions({ isSelf: false, canChangeRole: true, transferable: true })).toEqual(['change_role', 'transfer_ownership'])
    expect(memberActions({ isSelf: false, canChangeRole: true, transferable: false })).toEqual(['change_role'])
    expect(memberActions({ isSelf: false, canChangeRole: false, transferable: false })).toEqual([])
  })

  it('requires current password only when promoting a non-admin to admin', () => {
    expect(requiresPasswordForRoleChange('manager', 'admin')).toBe(true)
    expect(requiresPasswordForRoleChange('contributor', 'admin')).toBe(true)
    expect(requiresPasswordForRoleChange('reader', 'admin')).toBe(true)
    expect(requiresPasswordForRoleChange('admin', 'admin')).toBe(false)
    expect(requiresPasswordForRoleChange('contributor', 'manager')).toBe(false)
    expect(requiresPasswordForRoleChange('admin', 'reader')).toBe(false)
  })
})
