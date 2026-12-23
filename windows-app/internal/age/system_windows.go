package age

import (
	"context"
	"fmt"
	"runtime"
	"syscall"
	"time"
	"unsafe"

	"golang.org/x/sys/windows"
)

var (
	kernel32              = windows.NewLazySystemDLL("kernel32.dll")
	getUserDefaultGeoName = kernel32.NewProc("GetUserDefaultGeoName")

	combase                = windows.NewLazySystemDLL("combase.dll")
	roInitialize           = combase.NewProc("RoInitialize")
	roUninitialize         = combase.NewProc("RoUninitialize")
	roGetActivationFactory = combase.NewProc("RoGetActivationFactory")
	windowsCreateString    = combase.NewProc("WindowsCreateString")
	windowsDeleteString    = combase.NewProc("WindowsDeleteString")

	// The interfaces of Windows.System.User, from the metadata of Windows 11 25H2.
	iidUserStatics2 = windows.GUID{Data1: 0x74a37e11, Data2: 0x2eb5, Data3: 0x4487, Data4: [8]byte{0xb0, 0xd5, 0x2c, 0x67, 0x90, 0xe0, 0x13, 0xe9}}
	iidUser3        = windows.GUID{Data1: 0x520e18e2, Data2: 0xf00d, Data3: 0x53d1, Data4: [8]byte{0xa9, 0xf6, 0x88, 0xc6, 0x97, 0x56, 0x1d, 0xc0}}
	iidAsyncInfo    = windows.GUID{Data1: 0x00000036, Data4: [8]byte{0xc0, 0, 0, 0, 0, 0, 0, 0x46}}
)

// Where a method stands in the table of its interface. Every interface begins with the same six.
const (
	queryInterface = 0
	release        = 2

	statics2GetDefault = 6 // IUserStatics2
	user3GetAgeRange   = 6 // IUser3
	operationResults   = 8 // IAsyncOperation
	infoStatus         = 7 // IAsyncInfo
	infoError          = 8
	infoCancel         = 9
	rangeLower         = 6 // IUserAgeRange
	rangeUpper         = 7
)

const (
	multithreaded  = 1
	errNoInterface = syscall.Errno(windows.E_NOINTERFACE)
	classUnknown   = syscall.Errno(windows.REGDB_E_CLASSNOTREG)
)

// Country is the country or region chosen in Windows, such as "US", or "" when Windows does not say.
func Country() string {
	if getUserDefaultGeoName.Find() != nil {
		return ""
	}
	var name [16]uint16
	if n, _, _ := getUserDefaultGeoName.Call(uintptr(unsafe.Pointer(&name[0])), uintptr(len(name))); n == 0 {
		return ""
	}

	return windows.UTF16ToString(name[:])
}

// object is something Windows made, with the table of its methods.
type object struct{ methods *[16]uintptr }

// call keeps what the arguments point to in its place until the method returns, as syscall does for its own calls.
//
//go:uintptrescapes
func (o *object) call(method int, arguments ...uintptr) error {
	result, _, _ := syscall.SyscallN(o.methods[method], append([]uintptr{uintptr(unsafe.Pointer(o))}, arguments...)...)

	return failure(result)
}

func (o *object) as(iid *windows.GUID) (*object, error) {
	var other *object
	err := o.call(queryInterface, uintptr(unsafe.Pointer(iid)), uintptr(unsafe.Pointer(&other)))

	return other, err
}

func (o *object) release() {
	if o != nil {
		_ = o.call(release)
	}
}

// failure turns the result of a call into an error. Only a negative one is a failure.
func failure(result uintptr) error {
	if int32(result) >= 0 {
		return nil
	}

	return syscall.Errno(uint32(result))
}

func ask(ctx context.Context) (Group, error) {
	type answer struct {
		group Group
		err   error
	}
	answered := make(chan answer, 1)
	go func() {
		// Windows ties what follows to the thread.
		runtime.LockOSThread()
		defer runtime.UnlockOSThread()
		group, err := askWindows(ctx)
		answered <- answer{group, err}
	}()

	select {
	case a := <-answered:
		return a.group, a.err
	case <-ctx.Done():
		return Unknown, ctx.Err()
	}
}

func askWindows(ctx context.Context) (Group, error) {
	if err := combase.Load(); err != nil {
		return Unknown, ErrUnsupported
	}
	if result, _, _ := roInitialize.Call(multithreaded); failure(result) == nil {
		defer roUninitialize.Call()
	}

	operation, err := startAsking()
	if err != nil {
		return Unknown, err
	}
	defer operation.release()
	if err := finish(ctx, operation); err != nil {
		return Unknown, err
	}

	var ages *object
	if err := operation.call(operationResults, uintptr(unsafe.Pointer(&ages))); err != nil {
		return Unknown, fmt.Errorf("the answer cannot be read: %w", err)
	}
	if ages == nil {
		return Unknown, nil
	}
	defer ages.release()
	var lower, upper int32
	if err := ages.call(rangeLower, uintptr(unsafe.Pointer(&lower))); err != nil {
		return Unknown, err
	}
	if err := ages.call(rangeUpper, uintptr(unsafe.Pointer(&upper))); err != nil {
		return Unknown, err
	}

	return groupOf(lower, upper), nil
}

// startAsking calls User.GetDefault().GetUserAgeRangeAsync().
func startAsking() (*object, error) {
	const class = "Windows.System.User"
	text, err := windows.UTF16PtrFromString(class)
	if err != nil {
		return nil, err
	}
	var name uintptr
	if result, _, _ := windowsCreateString.Call(uintptr(unsafe.Pointer(text)), uintptr(len(class)), uintptr(unsafe.Pointer(&name))); failure(result) != nil {
		return nil, failure(result)
	}
	defer windowsDeleteString.Call(name)

	var statics *object
	result, _, _ := roGetActivationFactory.Call(name, uintptr(unsafe.Pointer(&iidUserStatics2)), uintptr(unsafe.Pointer(&statics)))
	if err := failure(result); err != nil {
		return nil, supported(err)
	}
	defer statics.release()
	var person *object
	if err := statics.call(statics2GetDefault, uintptr(unsafe.Pointer(&person))); err != nil {
		return nil, fmt.Errorf("Windows does not say who uses it: %w", err)
	}
	if person == nil {
		return nil, ErrUnsupported
	}
	defer person.release()
	tells, err := person.as(&iidUser3)
	if err != nil {
		return nil, supported(err)
	}
	defer tells.release()

	var operation *object
	if err := tells.call(user3GetAgeRange, uintptr(unsafe.Pointer(&operation))); err != nil {
		return nil, fmt.Errorf("Windows does not tell the age group: %w", err)
	}
	if operation == nil {
		return nil, ErrUnsupported
	}

	return operation, nil
}

// supported names the errors of a Windows that does not know the function yet.
func supported(err error) error {
	if err == errNoInterface || err == classUnknown {
		return ErrUnsupported
	}

	return err
}

// finish waits until Windows has the answer.
func finish(ctx context.Context, operation *object) error {
	const (
		started   = 0
		completed = 1
	)
	info, err := operation.as(&iidAsyncInfo)
	if err != nil {
		return err
	}
	defer info.release()
	ticker := time.NewTicker(20 * time.Millisecond)
	defer ticker.Stop()

	for {
		var status int32
		if err := info.call(infoStatus, uintptr(unsafe.Pointer(&status))); err != nil {
			return err
		}
		switch status {
		case started:
		case completed:
			return nil
		default:
			var code int32
			if err := info.call(infoError, uintptr(unsafe.Pointer(&code))); err != nil {
				return err
			}

			return fmt.Errorf("Windows does not tell the age group: %w", syscall.Errno(uint32(code)))
		}
		select {
		case <-ctx.Done():
			_ = info.call(infoCancel)
			return ctx.Err()
		case <-ticker.C:
		}
	}
}
