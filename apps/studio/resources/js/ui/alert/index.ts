import type { VariantProps } from "class-variance-authority"
import { cva } from "class-variance-authority"

export { default as Alert } from "./Alert.vue"
export { default as AlertDescription } from "./AlertDescription.vue"
export { default as AlertTitle } from "./AlertTitle.vue"

export const alertVariants = cva(
  "relative w-full rounded-[var(--r-lg)] border px-4 py-3 text-body grid has-[>svg]:grid-cols-[calc(var(--spacing)*4)_1fr] grid-cols-[0_1fr] has-[>svg]:gap-x-2 gap-y-1 items-start [&>svg]:size-4 [&>svg]:translate-y-0.5 [&>svg]:text-current",
  {
    variants: {
      variant: {
        default: "bg-card text-card-foreground",
        /* The bg-* group is one group to tailwind-merge, so the icon has to
           arrive as an arbitrary property or the fill drops it. */
        destructive:
          "flex items-center gap-2 rounded-[7px] border-0 bg-late-bg [background-image:var(--background-image-icon-alert)] bg-[length:13px_13px] bg-[position:9px_center] bg-no-repeat py-2 pr-2 pl-6 text-small  font-semibold text-destructive *:data-[slot=alert-description]:text-destructive/90",
        neutral:
          "flex flex-col gap-1 border-0 bg-sunk p-4 text-body text-foreground *:data-[slot=alert-title]:text-foreground *:data-[slot=alert-description]:text-foreground",
        danger:
          "flex flex-col gap-1 border-0 bg-late-bg p-4 text-body text-foreground *:data-[slot=alert-title]:text-destructive *:data-[slot=alert-description]:text-foreground",
        success:
          "flex flex-col gap-1 border-0 bg-ok-bg p-4 text-body text-foreground *:data-[slot=alert-title]:text-ok *:data-[slot=alert-description]:text-foreground",
        warning:
          "flex flex-col gap-1 border-0 bg-due-bg p-4 text-body text-foreground *:data-[slot=alert-title]:text-due *:data-[slot=alert-description]:text-foreground",
        info:
          "flex flex-col gap-1 border-0 bg-accent-bg p-4 text-body text-foreground *:data-[slot=alert-title]:text-foreground *:data-[slot=alert-description]:text-foreground",
      },
    },
    defaultVariants: {
      variant: "default",
    },
  },
)

export type AlertVariants = VariantProps<typeof alertVariants>
