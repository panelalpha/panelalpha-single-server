import { describe, expect, it } from 'vitest'
import { splitLastWord } from './feature-check'

describe('splitLastWord', () => {
  it.each([
    ['One login for all your servers', 'One login for all your ', 'servers'],
    ['GO!', '', 'GO!'],
    ['', '', ''],
    ['a  b', 'a  ', 'b'],
  ])('splits %j into head %j and last %j', (text, head, last) => {
    expect(splitLastWord(text)).toEqual({ head, last })
  })
})
