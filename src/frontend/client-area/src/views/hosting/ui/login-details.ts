export type LoginDetailsKind = 'ftp' | 'sftp' | 'ssh'

/** The values the login-details dialog shows. */
export interface LoginDetails {
  kind: LoginDetailsKind
  username: string
  host: string
  port: number
}

// The command is copied into a shell and is not quoted, so it is built only from plain words: the Engine allows
// `[a-zA-Z0-9_]` for an SFTP user, and the host is an IPv4 address or a domain. Anything else shows no command.
const SHELL_SAFE = /^[\w.-]+$/

/** The command to connect: none for FTP; SFTP and SSH use `sftp` (port 2222 serves SFTP only). */
export function loginDetailsCommand (kind: LoginDetailsKind, user: string, host: string, port: number): string | null {
  if (kind === 'ftp' || !SHELL_SAFE.test(user) || !SHELL_SAFE.test(host)) {
    return null
  }
  return `sftp -P ${port} ${user}@${host}`
}
