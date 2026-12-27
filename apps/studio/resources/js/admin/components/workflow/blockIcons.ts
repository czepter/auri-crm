import { Bell, CalendarCheck, CalendarClock, ClipboardList, GitBranch, Hourglass, Mail, MessageCircle, Send, Square, SquareCheck, StickyNote, Tag, Timer, Zap } from 'lucide-vue-next'
import type { Component } from 'vue'
import type { BlockKind } from '@/lib/workflow/edit'

export const BLOCK_ICONS: Record<BlockKind | 'trigger', Component> = {
  trigger: Zap,
  set_status: Tag,
  release_questionnaire: ClipboardList,
  message_mail: Mail,
  message_whatsapp: MessageCircle,
  manual_send: Send,
  note: StickyNote,
  task: SquareCheck,
  notify_team: Bell,
  wait_duration: Timer,
  wait_relative_date: CalendarClock,
  wait_event: Hourglass,
  branch: GitBranch,
  calendar: CalendarCheck,
  end: Square,
}
