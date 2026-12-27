import type { VariantProps } from "class-variance-authority"
import { cva } from "class-variance-authority"

export { default as Input } from "./Input.vue"

/*
 * The field, as forms.css draws it. Values are the .inp rule's own — this is
 * a port, not a redesign: the same one-pixel accent border on focus. The admin
 * sets --field-h so a field is as high as a Button; the portal leaves it auto. Written as utilities so a field can
 * be a component with a typed API, without the surface changing under it.
 *
 * `bg-background` rather than transparent because these fields sit on cards
 * that tint on hover, and a transparent input would tint with them.
 */
export const inputVariants = cva(
  [
    "w-full min-w-0 appearance-none rounded-[6px] border border-input bg-background font-sans font-normal text-foreground",
    "transition-[border-color] duration-[120ms] ease-out",
    "placeholder:text-faint hover:border-line-hover",
    "focus:border-ring focus:outline-none",
    "disabled:cursor-not-allowed disabled:opacity-50",
    "aria-invalid:border-destructive user-invalid:border-destructive user-invalid:focus:border-destructive",
    "file:border-0 file:bg-transparent file:font-semibold file:text-foreground",
  ],
  {
    variants: {
      size: {
        /* forms.css .inp */
        default: "h-[var(--field-h)] px-3 py-[var(--field-py)] text-body",
        /* forms.css select.inp.sm — the control that sits inside a row rather than a form */
        sm: "h-8 px-2 py-0 text-small ",
      },
    },
    defaultVariants: {
      size: "default",
    },
  },
)

export type InputVariants = VariantProps<typeof inputVariants>
