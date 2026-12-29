export type TeamHeadlineState =
  | { kind: 'expiring'; count: number }
  | { kind: 'pending'; count: number }
  | { kind: 'members'; count: number }

export type TeamMemberAction = 'change_role' | 'transfer_ownership'

export function teamHeadlineState(input: {
  expiringCount: number
  pendingCount: number
  memberCount: number
}): TeamHeadlineState {
  if (input.expiringCount > 0) return { kind: 'expiring', count: input.expiringCount }
  if (input.pendingCount > 0) return { kind: 'pending', count: input.pendingCount }
  return { kind: 'members', count: input.memberCount }
}

export function memberActions(member: {
  isSelf: boolean
  canChangeRole: boolean
  transferable: boolean
}): TeamMemberAction[] {
  if (member.isSelf) return []

  const actions: TeamMemberAction[] = []
  if (member.canChangeRole) actions.push('change_role')
  if (member.transferable) actions.push('transfer_ownership')
  return actions
}

export function requiresPasswordForRoleChange(currentRole: string, nextRole: string): boolean {
  return nextRole === 'admin' && currentRole !== 'admin'
}
