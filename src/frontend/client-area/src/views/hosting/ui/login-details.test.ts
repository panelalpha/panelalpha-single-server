import { describe, expect, it } from 'vitest'
import { loginDetailsCommand } from './login-details'

describe('loginDetailsCommand', () => {
  it('has no command for FTP', () => {
    expect(loginDetailsCommand('ftp', 'user', '203.0.113.24', 21)).toBeNull()
  })

  it('is the sftp command for SFTP and a shell for SSH', () => {
    expect(loginDetailsCommand('sftp', 'user', '203.0.113.24', 2222)).toBe('sftp -P 2222 user@203.0.113.24')
    expect(loginDetailsCommand('ssh', '1001-user', 'ssh.example.net', 22)).toBe('ssh -p 22 1001-user@ssh.example.net')
  })

  it.each([
    ['a user with a space', 'my user', '203.0.113.24'],
    ['a user with shell characters', 'user;rm', '203.0.113.24'],
    ['a host with shell characters', 'user', 'host$(id)'],
    ['an empty user', '', '203.0.113.24'],
  ])('has no command for %s', (_name, user, host) => {
    expect(loginDetailsCommand('sftp', user, host, 2222)).toBeNull()
  })

  it('keeps the command for a domain host with dots and dashes', () => {
    expect(loginDetailsCommand('sftp', 'user_1', 'my-site.example.com', 2222)).toBe('sftp -P 2222 user_1@my-site.example.com')
  })
})
