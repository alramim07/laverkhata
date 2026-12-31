import BrandManager from '../components/BrandManager'

/** Owner (Super Admin) brands (/brands): the owner-wide shared brand list. */
export default function OwnerBrands() {
  return <BrandManager mode="owner" />
}
