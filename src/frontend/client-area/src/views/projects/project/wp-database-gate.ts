import type { InstanceResource } from '@/entities/project/instance-resource'
import { isAdvancedHostingSectionVisible } from '@/views/projects/project/advanced/hosting-context/advanced-hosting-sections'
import { databaseTransferFolder } from '@/entities/wordpress/wp-database-transfer'

// The gate of the database download (Backups) and the SQL import (Databases). Both move a temporary SQL file through the project home, so
// they need a WordPress project on PHP hosting (a container keeps the dump in the container, where the host file manager may not read it),
// the config privilege for the Engine tool, the file manager (its privilege, and the section offered by the panel) for the file, and a main
// domain: the file goes into the domain folder (`databaseTransferFolder`), the one folder of the home the account can write.

/** `offeredSections` is `projectHostingSections(session.home)`. */
export function canTransferDatabase (instance: InstanceResource, offeredSections: readonly string[]): boolean {
  return (instance.type || 'wordpress') === 'wordpress'
    && !instance.isContainer
    && instance.hasManageConfigPrivilege()
    && instance.hasManageFileManagerPrivilege()
    && isAdvancedHostingSectionVisible(instance, offeredSections, 'file-manager')
    && databaseTransferFolder(instance.domain) !== null
}
