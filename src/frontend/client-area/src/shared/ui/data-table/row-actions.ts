/** One action of a row's ⋮ menu (`RowActionsMenu`); `label` is already translated, `destructive` paints it in the error colour. */
export interface RowAction {
  id: string
  label: string
  icon: string
  testid?: string
  destructive?: boolean
}
