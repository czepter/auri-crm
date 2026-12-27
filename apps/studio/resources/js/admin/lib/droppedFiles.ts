const hidden = (name: string) => name.startsWith('.')

async function walk(entry: FileSystemEntry): Promise<File[]> {
  if (hidden(entry.name)) return []

  if (entry.isFile) {
    return [await new Promise<File>((resolve, reject) => (entry as FileSystemFileEntry).file(resolve, reject))]
  }

  const reader = (entry as FileSystemDirectoryEntry).createReader()
  const children: FileSystemEntry[] = []

  // readEntries answers in batches (100 in Chromium); only an empty one means done.
  for (;;) {
    const batch = await new Promise<FileSystemEntry[]>((resolve, reject) => reader.readEntries(resolve, reject))
    if (batch.length === 0) break
    children.push(...batch)
  }

  return (await Promise.all(children.map(walk))).flat()
}

export async function droppedFiles(data: DataTransfer): Promise<File[]> {
  // The DataTransfer is emptied after the first await, so both lists are read before it.
  const entries = Array.from(data.items ?? [])
    .map((item) => item.webkitGetAsEntry?.())
    .filter((entry): entry is FileSystemEntry => entry != null)
  const plain = Array.from(data.files ?? []).filter((file) => !hidden(file.name))

  return entries.length === 0 ? plain : (await Promise.all(entries.map(walk))).flat()
}
