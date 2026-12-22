import { describe, expect, it } from 'vitest'
import { droppedFiles } from './droppedFiles'

const file = (name: string) => ({ name, isFile: true, file: (done: (f: File) => void) => done(new File(['x'], name)) })

const folder = (name: string, ...batches: unknown[][]) => ({
  name,
  isFile: false,
  createReader: () => {
    const left = [...batches]
    return { readEntries: (done: (entries: unknown[]) => void) => done(left.shift() ?? []) }
  },
})

const transfer = (entries: unknown[], files: File[] = []) =>
  ({ items: entries.map((entry) => ({ webkitGetAsEntry: () => entry })), files }) as unknown as DataTransfer

describe('droppedFiles', () => {
  it('walks folders through every readEntries batch and skips dotfiles', async () => {
    const files = await droppedFiles(
      transfer([
        folder('shoot', [file('a.jpg'), file('.DS_Store')], [folder('more', [file('b.jpg')]), folder('.git', [file('c.jpg')])]),
        file('d.jpg'),
      ]),
    )

    expect(files.map((f) => f.name)).toEqual(['a.jpg', 'b.jpg', 'd.jpg'])
  })

  it('reads every entry before the DataTransfer is emptied', async () => {
    const data = transfer([folder('shoot', [file('a.jpg')]), file('b.jpg')])
    const result = droppedFiles(data)
    ;(data as unknown as { items: unknown[] }).items.length = 0

    expect((await result).map((f) => f.name)).toEqual(['a.jpg', 'b.jpg'])
  })

  it('takes the plain file list where there are no entries', async () => {
    const files = await droppedFiles(transfer([], [new File(['x'], 'a.jpg'), new File(['x'], '.hidden')]))

    expect(files.map((f) => f.name)).toEqual(['a.jpg'])
  })
})
